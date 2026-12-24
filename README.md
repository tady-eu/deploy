# Blue/green deploy

Deployer recipe for blue/green deploys of Docker Compose apps. How it works and all `bg_*` options:
see the top of `bluegreen.php`. A working example app is in `tests/fixture`, its config in `tests/deploy.php`.

Install:

```bash
composer require --dev tady-eu/deploy
```

In the project's `deploy.php`:

```php
require 'recipe/common.php';
require __DIR__ . '/vendor/tady-eu/deploy/bluegreen.php';
```

The app also needs `compose.app.yaml` and `compose.edge.yaml`: see `compose.example.yaml`.

First run `dep bg:edge`, then `dep deploy`. Also `dep rollback` and `dep bg:status`.

## Keeping deploy files out of containers

Add to the project's `.dockerignore`:

```
.git
.env.local
.env.*.local
deploy.php
bin/deploy
compose*.yaml
```

The deploy stops if `deploy.php` or `compose.app.yaml` is found in the app image (outside `vendor/`).

`.dockerignore` does not affect mounts. In production never mount the deploy path writable or `docker.sock`
into a container, and hide `shared/` and `.dep/` from the edge nginx as `tests/fixture/compose.edge.yaml` does.
Dev containers usually mount the sources writable, so deploy from a separate clean checkout or CI.

## Tests

`composer install && tests/run.sh` deploys the fixture to a Docker-in-Docker server and runs the failure
drills. `tests/run.sh down` cleans up.
