.PHONY: setup up down test test-a test-b test-c test-committed test-failure-matrix bench bench-check bench-matrix bench-heavy bench-scale bench-parallel lint analyze check

setup:
	composer install

up:
	docker compose up -d --wait

down:
	docker compose down

test: test-c

test-a:
	HEAVY_WORLD_STRATEGY=a HEAVY_WORLD_PROFILE=small php vendor/bin/kaly-tests --bootstrap=vendor/autoload.php --tests=tests/Integration

test-b:
	HEAVY_WORLD_STRATEGY=b HEAVY_WORLD_PROFILE=small php vendor/bin/kaly-tests --bootstrap=vendor/autoload.php --tests=tests/Integration

test-c:
	HEAVY_WORLD_STRATEGY=c HEAVY_WORLD_PROFILE=small php vendor/bin/kaly-tests --bootstrap=vendor/autoload.php --tests=tests/Integration

test-committed:
	HEAVY_WORLD_COMMITTED=1 HEAVY_WORLD_PROFILE=small php vendor/bin/kaly-tests --bootstrap=vendor/autoload.php --tests=tests/Committed

test-failure-matrix:
	php tests/failure-matrix.php

bench:
	php bin/benchmark.php --profile=small --workers=1 --strategies=a,b,c

bench-check:
	php bin/benchmark.php --profile=small --workers=1 --strategies=a,b,c --out=benchmarks/results/ci-benchmark.json
	php tests/assert-benchmark.php benchmarks/results/ci-benchmark.json

bench-matrix:
	php bin/benchmark-matrix.php --profile=small --workers=1 --strategies=a,b,c --iterations=3 --out=benchmarks/results/matrix-small-w1.json

bench-heavy:
	php bin/benchmark.php --profile=heavy --workers=1 --strategies=a,c

bench-scale:
	php bin/benchmark.php --profile=standard --workers=1 --strategies=c --out=benchmarks/results/scale-standard-c.json
	php bin/benchmark.php --profile=heavy --workers=1 --strategies=c --out=benchmarks/results/scale-heavy-c.json

bench-parallel:
	php bin/benchmark.php --profile=small --workers=4 --strategies=a,c --out=benchmarks/results/benchmark-small-w4.json

lint:
	find src fixtures tests bin static -name '*.php' -print0 | xargs -0 -n1 php -l

analyze:
	php vendor/bin/mago analyze --minimum-fail-level warning

check: lint analyze test-c test-committed test-failure-matrix
