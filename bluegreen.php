<?php

/*
 * Blue/green deploy of a Docker Compose app on top of Deployer's release model.
 *
 * Every release N gets its own image ({{bg_image}}:N) and compose project ({{application}}-rN),
 * built from releases/N/compose.app.yaml. The permanent edge nginx includes current/.bg/*.conf,
 * which it reads only on reload: flipping `current` changes nothing until `nginx -t && nginx -s reload`.
 * Release images are removed together with their release dirs (deploy:cleanup).
 *
 * The link flip and the nginx reload happen inside one task (deploy:symlink, rollback): Deployer
 * workers talk to the master only between tasks, so a failure there can't leave `current` flipped
 * while nginx still serves the old release.
 */

namespace Deployer;

set('bg_image', '{{application}}-app');
set('bg_web', ['app']);          // started and health-gated before the switch; first one runs bg_pre_switch
set('bg_workers', []);           // started only after the previous release is down (singletons stay single)
set('bg_pre_switch', '');        // e.g. migrations, run in the new release before the switch
set('bg_smoke', '');             // URL curl'ed on the server after the switch; '' = skip
set('bg_drain', 10);             // seconds old release keeps running after the switch
set('bg_health_timeout', 120);
set('bg_timeout', 1800);         // build / up
set('bg_edge_files', ['compose.edge.yaml']);
// http-context include for edge nginx; {release} is replaced. Override for proxy_pass apps.
set('bg_nginx', <<<'NGINX'
    upstream app_backend { server app-r{release}:9000; }
    map "" $bg_release { default {release}; }
    include /app/releases/{release}/docker/nginx/site.conf;
    NGINX);

function bg_compose(string $release, string $args): string
{
    return "cd {{deploy_path}}/releases/$release && BG_RELEASE=$release BG_IMAGE={{bg_image}} "
        . "docker compose -p {{application}}-r$release -f compose.app.yaml $args";
}

function bg_edge(string $args): string
{
    return "docker compose -p {{application}}-edge -f {{deploy_path}}/edge/compose.edge.yaml $args";
}

function bg_current(): ?string
{
    return test('[ -L {{current_path}} ]') ? basename(run('readlink {{current_path}}')) : null;
}

function bg_link(?string $release): void
{
    $release === null
        ? run('rm -f {{current_path}}')
        : run("cd {{deploy_path}} && {{bin/symlink}} releases/$release {{current_path}}");
}

// `current` already points at $new (same task). Reload nginx; on failure point it back at $prev and drop $new.
function bg_switch(string $new, ?string $prev): void
{
    try {
        run(bg_edge('exec -T nginx nginx -t'));
        run(bg_edge('exec -T nginx nginx -s reload'));
        if ($url = get('bg_smoke')) {
            sleep(2);
            run('curl -fsS -o /dev/null --max-time 10 ' . quote($url));
        }
    } catch (\Throwable $e) {
        warning("Switch to release $new failed, reverting to " . ($prev ?? 'nothing'));
        bg_link($prev);
        run(bg_edge('exec -T nginx nginx -s reload'), nothrow: true);
        writeln(run(bg_compose($new, 'logs --tail=50'), nothrow: true));
        run(bg_compose($new, 'down'), nothrow: true);
        throw $e;
    }

    if ($prev !== null && $prev !== $new) {
        sleep((int) get('bg_drain'));
        run(bg_compose($prev, 'down'), timeout: (int) get('bg_timeout'));
    }
    if ($workers = get('bg_workers')) {
        run(bg_compose($new, 'up -d --no-build ' . implode(' ', $workers)));
    }
    info("release $new is live");
}

// Deploy files don't belong in the image: a compromised container could read hosts and paths from them.
function bg_check_image(string $release): void
{
    $found = run("docker run --rm --network none --user 0 --entrypoint find {{bg_image}}:$release / -xdev -type f "
        . "'(' -name deploy.php -o -name compose.app.yaml ')' -not -path '*/vendor/*'");
    if ($found !== '') {
        throw new \RuntimeException("Deploy files in the image, add them to .dockerignore: " . str_replace("\n", ', ', $found));
    }
}

desc('Builds and starts the new release, health-gated');
task('bg:start', function () {
    $new = basename(get('release_path'));
    set('bg_new', $new);
    set('bg_prev', bg_current());
    $web = implode(' ', get('bg_web'));

    run(bg_compose($new, 'build'), timeout: (int) get('bg_timeout'));
    bg_check_image($new);
    run(bg_compose($new, "up -d --wait --wait-timeout {{bg_health_timeout}} $web"), timeout: (int) get('bg_timeout'));
    if ($cmd = get('bg_pre_switch')) {
        run(bg_compose($new, 'exec -T ' . get('bg_web')[0] . ' sh -c ' . quote($cmd)), timeout: (int) get('bg_timeout'));
    }
    $conf = str_replace('{release}', $new, get('bg_nginx'));
    run("mkdir -p {{deploy_path}}/releases/$new/.bg && printf '%s\\n' " . quote($conf) . " > {{deploy_path}}/releases/$new/.bg/nginx.conf");
});

desc('Points current at the new release and switches edge nginx to it');
task('deploy:symlink', function () {
    run(get('use_atomic_symlink')
        ? 'mv -T {{deploy_path}}/release {{current_path}}'
        : 'cd {{deploy_path}} && {{bin/symlink}} {{release_path}} {{current_path}} && rm release');
    bg_switch(get('bg_new'), get('bg_prev'));
});

desc('Removes images of release dirs deleted by cleanup');
task('bg:prune', function () {
    foreach (explode("\n", run("docker image ls {{bg_image}} --format '\\{{.Tag}}'")) as $tag) {
        if (!ctype_digit($tag) || test("[ -d {{deploy_path}}/releases/$tag ]")) {
            continue;
        }
        run("docker ps -aq --filter ancestor={{bg_image}}:$tag | xargs -r docker rm -f");
        run("docker image rm {{bg_image}}:$tag");
    }
});

task('bg:failed', function () {
    // The new release: the `release` link until deploy:symlink moves it, bg_new after (reverted switch).
    // Never touch the release that is live (failure after a successful switch, e.g. in cleanup).
    // The dir goes too: Deployer keeps failed release dirs, which would count toward keep_releases
    // and become rollback candidates. Its image is removed by the next bg:prune.
    $new = test('[ -L {{deploy_path}}/release ]')
        ? basename(run('readlink {{deploy_path}}/release'))
        : (has('bg_new') ? get('bg_new') : null);
    if ($new !== null && $new !== bg_current()) {
        run(bg_compose($new, 'down'), nothrow: true);
        run("rm -rf {{deploy_path}}/releases/$new {{deploy_path}}/release");
    }
})->hidden();

desc('Rolls back to the previous release (or -o rollback_candidate=N): start, health-gate, switch');
task('rollback', function () {
    $bad = bg_current();
    $new = get('rollback_candidate');
    if (!test("[ -d {{deploy_path}}/releases/$new ]")) {
        throw new \RuntimeException("Release $new not found.");
    }
    try {
        run(bg_compose($new, 'up -d --no-build --wait --wait-timeout {{bg_health_timeout}} ' . implode(' ', get('bg_web'))), timeout: (int) get('bg_timeout'));
    } catch (\Throwable $e) {
        warning("Release $new did not start, keeping $bad");
        run(bg_compose($new, 'down'), nothrow: true);
        throw $e;
    }
    bg_link($new);
    bg_switch($new, $bad);
    run("echo '" . timestamp() . ",{{user}}' > {{deploy_path}}/releases/$bad/BAD_RELEASE");
});

desc('Shows the live release and its containers');
task('bg:status', function () {
    $current = bg_current();
    if ($current === null) {
        warning('No release is live.');
        return;
    }
    info("live release: $current (" . run("docker image inspect --format '\\{{.Id}}' {{bg_image}}:$current", nothrow: true) . ')');
    writeln(run(bg_compose($current, 'ps')));
    writeln(run(bg_edge('ps'), nothrow: true));
});

desc('Creates or updates the permanent edge stack (nginx, db) from {{target}}');
task('bg:edge', function () {
    $env = ['GIT_SSH_COMMAND' => get('git_ssh_command')];
    $repo = '{{deploy_path}}/.dep/repo';
    run("[ -f $repo/HEAD ] || git clone --mirror {{repository}} $repo", env: $env);
    run("git --git-dir=$repo remote update", env: $env);
    $files = implode(' ', array_map(quote(...), get('bg_edge_files')));
    run("mkdir -p {{deploy_path}}/edge {{deploy_path}}/shared && git --git-dir=$repo archive {{target}} -- $files | tar -x -C {{deploy_path}}/edge");
    run(bg_edge('up -d --wait'), timeout: (int) get('bg_timeout'));
});

before('deploy:symlink', 'bg:start');
after('deploy:cleanup', 'bg:prune');
after('deploy:failed', 'bg:failed');
after('deploy:failed', 'deploy:unlock');

before('rollback', 'deploy:lock');
after('rollback', 'deploy:unlock');
fail('rollback', 'deploy:unlock');

/*
 * Deployer 8 bug: the master listens on 127.0.0.1, but workers connect to "localhost", which curl tries as ::1
 * first. If another program (e.g. NFS) listens on the same port on IPv6, the task fails with "Connection reset
 * by peer" or "Empty reply from server". WorkerCommand calls define() unqualified, so this function shadows it.
 */

namespace Deployer\Command;

function define(string $name, mixed $value): bool
{
    return \define($name, $name === 'MASTER_ENDPOINT' ? str_replace('//localhost:', '//127.0.0.1:', $value) : $value);
}
