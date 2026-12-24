FROM php:8.3-fpm-alpine
RUN apk add --no-cache fcgi \
 && printf 'ping.path = /ping\nclear_env = no\n' >> /usr/local/etc/php-fpm.d/zz-docker.conf
COPY . /srv/app
