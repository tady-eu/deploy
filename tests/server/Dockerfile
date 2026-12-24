# Fake production server for tests/run.sh: sshd + its own Docker daemon.
FROM docker:29-dind
RUN apk add --no-cache bash git openssh-server curl coreutils tar \
 && adduser -D -s /bin/bash deploy \
 && addgroup deploy docker \
 && sed -i 's/^deploy:!/deploy:*/' /etc/shadow
COPY entrypoint.sh /usr/local/bin/server-entrypoint
ENV DOCKER_TLS_CERTDIR=""
ENTRYPOINT ["/usr/local/bin/server-entrypoint"]
