FROM php:8.5-apache

LABEL org.opencontainers.image.title="fake-montonio" \
      org.opencontainers.image.description="A stand-in for Montonio's Stargate payments API, for development and tests. No money moves." \
      org.opencontainers.image.source="https://github.com/kallevaravas/fake-montonio" \
      org.opencontainers.image.licenses="MIT"

# GD draws the bank badges (PNG); its built-in font needs no FreeType
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpng-dev \
    && docker-php-ext-install gd \
    && rm -rf /var/lib/apt/lists/*

COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/fake-montonio.ini
COPY docker/entrypoint.sh /usr/local/bin/fake-montonio-entrypoint
COPY bin /app/bin
COPY public /app/public
COPY src /app/src

RUN chmod 755 /usr/local/bin/fake-montonio-entrypoint /app/bin/worker \
    && echo "ServerName fake-montonio" > /etc/apache2/conf-enabled/servername.conf \
    && mkdir -p /data \
    && chown www-data:www-data /data

ENV FAKE_MONTONIO_DATABASE=/data/fake-montonio.sqlite

EXPOSE 80

HEALTHCHECK --interval=10s --timeout=3s --start-period=5s \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1/_fake/health") === false ? 1 : 0);'

ENTRYPOINT ["fake-montonio-entrypoint"]
CMD ["apache2-foreground"]
