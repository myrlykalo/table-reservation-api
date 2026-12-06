FROM php:8.4-cli

WORKDIR /app
COPY . /app

ENV BOOKING_DB=/app/.data/restaurant.sqlite3
EXPOSE 8000

CMD ["php", "-S", "0.0.0.0:8000", "-t", "public", "public/router.php"]
