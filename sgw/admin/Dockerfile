FROM php:8.3-fpm-alpine

RUN apk add --no-cache nginx tzdata && \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" && \
    printf "expose_php = Off\ndisplay_errors = Off\nupload_max_filesize = 100M\npost_max_size = 105M\n" \
      > "$PHP_INI_DIR/conf.d/99-subsieve.ini"
ENV TZ=Asia/Shanghai

COPY nginx.conf /etc/nginx/nginx.conf
COPY src/ /var/www/html/
RUN chown -R nginx:nginx /var/www/html

COPY entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

EXPOSE 64444

ENTRYPOINT ["/entrypoint.sh"]
