.PHONY: setup run test docker-run docker-test

setup:
	composer install
	touch database/database.sqlite
	php artisan migrate

run:
	php artisan serve

test:
	php artisan test

docker-run:
	docker-compose up --build -d
	docker-compose exec app php artisan migrate

docker-test:
	docker-compose exec app php artisan test