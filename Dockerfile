FROM php:8.3-cli
RUN docker-php-ext-install pdo_mysql
WORKDIR /app
COPY . /app
ENV PHP_CLI_SERVER_WORKERS=4
CMD ["sh", "-c", "php -S 0.0.0.0:${PORT:-8080} -t /app"]






