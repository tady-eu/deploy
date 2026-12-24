<?php

// Deploys tests/fixture to the fake server from tests/run.sh.

namespace Deployer;

require 'recipe/common.php';
require __DIR__ . '/../bluegreen.php';

set('application', 'fixture');
set('repository', '/srv/git/fixture.git');
set('keep_releases', 3);

set('bg_web', ['app']);
set('bg_workers', ['worker']);
set('bg_smoke', 'http://127.0.0.1:10030/');
set('bg_drain', 1);
set('bg_health_timeout', 30);
set('bg_edge_files', ['compose.edge.yaml', 'docker/nginx/nginx.conf']);

host('test')
    ->setHostname('127.0.0.1')
    ->setPort(2222)
    ->setRemoteUser('deploy')
    ->setIdentityFile(__DIR__ . '/../var/deploy-test/id_ed25519')
    ->setSshArguments(['-o StrictHostKeyChecking=no', '-o UserKnownHostsFile=/dev/null', '-o LogLevel=ERROR'])
    ->set('deploy_path', '/srv/apps/fixture')
    ->set('branch', 'main');

task('test:endpoint', function () {
    if (!str_starts_with(MASTER_ENDPOINT, 'http://127.0.0.1:')) {
        throw new \RuntimeException('Worker connects to ' . MASTER_ENDPOINT);
    }
});
