.PHONY: up down restart build shell migrate seed test lint analyse logs

up:
	docker-compose up -d

down:
	docker-compose down

restart:
	docker-compose restart

build:
	docker-compose build --no-cache

shell:
	docker-compose exec app bash

migrate:
	docker-compose exec app php artisan migrate

migrate-fresh:
	docker-compose exec redis redis-cli FLUSHALL
	docker-compose exec app php artisan migrate:fresh --seed

seed:
	docker-compose exec app php artisan db:seed

test:
	docker-compose exec app ./vendor/bin/pest --parallel

lint:
	docker-compose exec app ./vendor/bin/pint

analyse:
	docker-compose exec app ./vendor/bin/phpstan analyse

logs:
	docker-compose logs -f app

tinker:
	docker-compose exec app php artisan tinker

routes:
	docker-compose exec app php artisan route:list --path=api
