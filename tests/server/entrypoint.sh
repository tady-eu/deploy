#!/bin/sh
set -e
ssh-keygen -A
install -d -o deploy -g deploy -m 700 /home/deploy/.ssh
install -o deploy -g deploy -m 600 /keys/id.pub /home/deploy/.ssh/authorized_keys
install -d -o deploy -g deploy /srv/apps /srv/git
for repo in fixture; do
    [ -d "/srv/git/$repo.git" ] || su deploy -c "git init -q --bare -b main /srv/git/$repo.git"
done
/usr/sbin/sshd
exec dockerd-entrypoint.sh
