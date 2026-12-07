# EcoMonitor Platform: Laravel 12 + Vue.js 3, recolector hibrido (puertos seriales + APIs)
FROM php:8.3-cli

# python3: estaciones y API simuladas · procps: pkill para la demo de fallas · pcntl: Ctrl+C limpio
RUN apt-get update \
 && apt-get install -y --no-install-recommends python3 unzip git procps \
 && docker-php-ext-install pcntl \
 && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Proyecto Laravel limpio; encima se copian los archivos de EcoMonitor
WORKDIR /opt
RUN composer create-project "laravel/laravel:^12.0" ecomonitor --prefer-dist --no-interaction --no-progress
WORKDIR /opt/ecomonitor
COPY laravel/ ./
COPY simuladores/ ./simuladores/
COPY pruebas/ ./pruebas/
COPY bin/ ./bin/
COPY docker/arranque.sh ./docker/arranque.sh

# Si una prueba falla, la imagen no se construye:
#   php artisan test                  API JSON, dashboard y comando (Laravel)
#   pruebas/prueba_recolector.php     recolector contra estaciones y API simuladas
RUN php artisan migrate --force \
 && php artisan test \
 && php pruebas/prueba_recolector.php

EXPOSE 8000
HEALTHCHECK --interval=5s --timeout=3s --retries=6 \
  CMD php -r 'exit(@file_get_contents("http://127.0.0.1:8000/api/estado") === false ? 1 : 0);'
CMD ["sh", "docker/arranque.sh"]
