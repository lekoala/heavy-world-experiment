.PHONY: test-phpunit setup setup-js up down test test-a test-b test-c test-committed test-failure-matrix test-cross-dirty test-transaction-cost test-restoration-variants test-restoration-concurrency probe-cross-concurrency test-cross-browser test-cross-browser-strategies test-cross-browser-shuffle test-cross-negative test-cross-retry test-cross-ordering bench bench-check bench-matrix bench-heavy bench-scale bench-parallel bench-cross-http bench-cross-browser bench-cross-dirty bench-cross-check bench-cross-ci bench-transaction-cost bench-transaction-cost-ci bench-coordination-tax bench-coordination-tax-ci bench-representation-tax bench-representation-tax-ci bench-rigor-tax bench-rigor-tax-ci bench-guarantee-propagation bench-guarantee-propagation-ci bench-observation-tax bench-observation-tax-ci bench-doctrine-uow bench-doctrine-uow-ci bench-query-cost bench-query-cost-ci bench-memoization-cost bench-memoization-cost-ci bench-scoped-cache bench-scoped-cache-ci bench-di-cost bench-di-cost-ci bench-di-transfer bench-di-transfer-ci bench-tpl-transfer bench-tpl-transfer-ci bench-di-semantic bench-query-lifecycle bench-query-lifecycle-ci bench-result-cache bench-result-cache-ci bench-template-cost bench-template-cost-ci bench-query-plans bench-query-plans-ci bench-infra-sensitivity bench-infra-sensitivity-ci bench-e2e-preparation bench-e2e-preparation-ci bench-parallel-e2e bench-parallel-e2e-ci bench-concurrency-tax bench-concurrency-tax-ci bench-concurrency-economics bench-concurrency-economics-ci bench-bootgly-concurrency bench-bootgly-concurrency-ci bootgly-php86-image real-site-php86-image bench-real-site-concurrency bench-real-site-concurrency-ci bench-real-workload-transfer bench-real-workload-transfer-ci bench-kaly-portability bench-kaly-portability-ci bench-native-runtime-economics bench-native-runtime-economics-ci bench-moving-world bench-moving-world-ci test-moving-world-cleanup test-reference-artifact-adapter test-concurrent-development-artifact test-concurrent-development-matrix qualify-concurrent-development probe-concurrent-development matrix-concurrent-development bench-concurrent-development-ci probe-transaction-cost bench-cross-restoration bench-cross-restoration-heavy test-runtime-shift test-runtime-shift-ci bench-runtime-shift bench-runtime-amortization probe-runtime-isolation probe-runtime-persistent-pdo bench-runtime-longevity bench-runtime-concurrency bench-runtime-saturation lint analyze check check-cross

REAL_SITE_BASE_PORT ?= 18120
REAL_SITE_POSTGRES_CONTAINER ?=
REAL_WORKLOAD_BASE_PORT ?= 19120
KALY_PORTABILITY_BASE_PORT ?= 20120
NATIVE_RUNTIME_BASE_PORT ?= 21120

setup:
	composer install

setup-js:
	npm ci
	npx playwright install --with-deps chromium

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

test-phpunit:
	php vendor/bin/phpunit

test-committed:
	HEAVY_WORLD_COMMITTED=1 HEAVY_WORLD_PROFILE=small php vendor/bin/kaly-tests --bootstrap=vendor/autoload.php --tests=tests/Committed

test-failure-matrix:
	php tests/failure-matrix.php

test-cross-dirty:
	php tests/cross-process-dirty-matrix.php

test-transaction-cost:
	php tests/transaction-cost-matrix.php

probe-transaction-cost:
	php tests/transaction-cost-matrix.php benchmarks/results/transaction-cost-correctness.json

test-restoration-variants:
	php tests/restoration-variant-matrix.php

test-restoration-sequences:
	php tests/restoration-sequence-matrix.php

test-restoration-concurrency:
	php tests/restoration-concurrency-matrix.php

probe-cross-concurrency:
	php tests/restoration-concurrency-matrix.php benchmarks/results/cross-process-concurrency-probes.json

test-cross-browser:
	npm run test:browser

test-cross-browser-strategies:
	for strategy in e1 e2 e3 e4; do HWXP_STRATEGY=$$strategy npx playwright test tests/browser/cross-process.spec.mjs || exit 1; done

test-cross-browser-shuffle:
	npm run test:browser:shuffle

test-cross-negative:
	npm run test:browser:negative

test-cross-retry:
	rm -f runtime/retry-probe.marker
	npm run test:browser:retry

test-cross-ordering:
	node scripts/check-ordering.mjs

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

bench-cross-http:
	node benchmarks/cross-process/http-matrix.mjs --iterations=3 --scenarios=12 --profile=small --out=benchmarks/results/cross-process-http-matrix.json

bench-cross-check: bench-cross-http
	php tests/assert-cross-benchmark.php benchmarks/results/cross-process-http-matrix.json

bench-cross-ci:
	node benchmarks/cross-process/http-matrix.mjs --iterations=1 --scenarios=4 --profile=probe --out=benchmarks/results/ci-cross-process-http-matrix.json
	php tests/assert-cross-benchmark.php benchmarks/results/ci-cross-process-http-matrix.json

bench-doctrine-uow-ci:
	php bin/doctrine-uow-bench.php --profiles=probe --cycles=1 --orders=2
	php bin/doctrine-uow.php
	php tests/assert-doctrine-uow.php

bench-query-cost-ci:
	php bin/query-cost.php --scales=1,25,50 --out=benchmarks/results/ci-query-cost.json
	php tests/assert-query-cost.php benchmarks/results/ci-query-cost.json

bench-e2e-preparation-ci:
	rm -f benchmarks/results/ci-e2e-preparation.jsonl
	HWXP_E2E_PREP_OUT=benchmarks/results/ci-e2e-preparation.jsonl HWXP_E2E_REPS=2 npx playwright test tests/browser/e2e-preparation.spec.mjs --workers=1
	php bin/e2e-preparation-report.php --in=benchmarks/results/ci-e2e-preparation.jsonl --out=benchmarks/results/ci-e2e-preparation.json
	php tests/assert-e2e-preparation.php benchmarks/results/ci-e2e-preparation.json

bench-e2e-preparation:
	rm -f benchmarks/results/e2e-preparation.jsonl
	HWXP_E2E_PREP_OUT=benchmarks/results/e2e-preparation.jsonl HWXP_E2E_REPS=5 npx playwright test tests/browser/e2e-preparation.spec.mjs --workers=1
	php bin/e2e-preparation-report.php --in=benchmarks/results/e2e-preparation.jsonl
	php tests/assert-e2e-preparation.php

bench-infra-sensitivity-ci:
	php bin/infra-sensitivity.php --scale=30 --reps=2 --out=benchmarks/results/ci-infra-sensitivity.json
	php tests/assert-infra-sensitivity.php benchmarks/results/ci-infra-sensitivity.json

bench-infra-sensitivity:
	php bin/infra-sensitivity.php
	php tests/assert-infra-sensitivity.php

bench-query-plans-ci:
	php bin/query-plans.php --out=benchmarks/results/ci-query-plans.json
	php tests/assert-query-plans.php benchmarks/results/ci-query-plans.json

bench-query-plans:
	php bin/query-plans.php
	php tests/assert-query-plans.php

bench-query-cost:
	php bin/query-cost.php
	php tests/assert-query-cost.php

bench-memoization-cost-ci:
	php bin/memoization-cost.php --scales=1,25,50 --out=benchmarks/results/ci-memoization-cost.json
	php tests/assert-memoization-cost.php benchmarks/results/ci-memoization-cost.json

bench-memoization-cost:
	php bin/memoization-cost.php
	php tests/assert-memoization-cost.php

bench-di-semantic:
	php bin/di-semantic-cost.php

bench-template-cost:
	php bin/template-cost.php
	php tests/assert-template-cost.php

bench-template-cost-ci:
	php bin/template-cost.php --sections=5,20 --cycles=2 --out=benchmarks/results/ci-template-cost.json
	php tests/assert-template-cost.php benchmarks/results/ci-template-cost.json
	php tests/assert-di-semantic-cost.php

bench-di-cost-ci:
	php -d memory_limit=2G bin/di-resolution-cost.php --sizes=10,50 --cycles=3 --out=benchmarks/results/ci-di-resolution-cost.json
	php tests/assert-di-resolution-cost.php benchmarks/results/ci-di-resolution-cost.json
	php bin/di-semantic-cost.php

bench-di-cost:
	php -d memory_limit=2G bin/di-resolution-cost.php
	php tests/assert-di-resolution-cost.php

bench-di-transfer:
	php bin/di-transfer-setup.php
	php bin/di-transfer-cost.php
	php tests/assert-di-transfer.php

bench-di-transfer-ci:
	php bin/di-transfer-setup.php
	php bin/di-transfer-cost.php --sizes=50 --samples=2 --envs=host --out=benchmarks/results/ci-di-transfer-cost.json
	php tests/assert-di-transfer.php benchmarks/results/ci-di-transfer-cost.json

bench-tpl-transfer:
	php bin/tpl-transfer-setup.php
	php bin/tpl-transfer-cost.php
	php tests/assert-tpl-transfer.php

bench-tpl-transfer-ci:
	php bin/tpl-transfer-setup.php
	php bin/tpl-transfer-cost.php --sizes=5 --samples=2 --workloads=structural --out=benchmarks/results/ci-tpl-transfer-cost.json
	php tests/assert-tpl-transfer.php benchmarks/results/ci-tpl-transfer-cost.json --sizes=5 --samples=2 --workloads=structural

bench-scoped-cache-ci: bench-scoped-cache

bench-query-lifecycle:
	php bin/query-lifecycle.php
	php bin/orm-compile-cost.php
	php bin/plan-selectivity.php
	php tests/assert-query-lifecycle.php

bench-query-lifecycle-ci:
	php bin/query-lifecycle.php --rows=100 --cycles=2 --latency=0,1 --out=benchmarks/results/ci-query-lifecycle.json
	php bin/orm-compile-cost.php --cycles=2 --out=benchmarks/results/ci-orm-compile-cost.json
	php bin/plan-selectivity.php --rows=10000 --out=benchmarks/results/ci-plan-selectivity.json
	php tests/assert-query-lifecycle.php benchmarks/results/ci-query-lifecycle.json benchmarks/results/ci-orm-compile-cost.json benchmarks/results/ci-plan-selectivity.json

bench-result-cache:
	php bin/result-cache-cost.php
	php tests/assert-result-cache.php

bench-result-cache-ci:
	php bin/result-cache-cost.php --products=100 --requests=6 --cycles=2 --out=benchmarks/results/ci-result-cache-cost.json
	php tests/assert-result-cache.php benchmarks/results/ci-result-cache-cost.json

bench-scoped-cache:
	php bin/scoped-cache-correctness.php
	php tests/assert-scoped-cache-correctness.php

bench-doctrine-uow:
	php bin/doctrine-uow-bench.php --profiles=small,standard --cycles=5
	php bin/doctrine-uow.php
	php tests/assert-doctrine-uow.php

bench-transaction-cost-ci:
	php bin/transaction-cost.php --profiles=probe --cycles=1 --orders=2 --import-rows=10 --out=benchmarks/results/ci-transaction-cost.json
	php tests/assert-transaction-cost-benchmark.php benchmarks/results/ci-transaction-cost.json

bench-transaction-cost:
	php bin/transaction-cost.php --profiles=small,standard --cycles=5 --out=benchmarks/results/transaction-cost.json
	php tests/assert-transaction-cost-benchmark.php benchmarks/results/transaction-cost.json

bench-coordination-tax-ci:
	php -d zend.assertions=1 bin/coordination-tax.php --operations=8 --workers=1,2 --work-ms=2 --repetitions=1 --profile=coordination-probe --out=benchmarks/results/ci-coordination-tax.json
	php tests/assert-coordination-tax.php benchmarks/results/ci-coordination-tax.json

bench-coordination-tax:
	php -d zend.assertions=1 bin/coordination-tax.php --out=benchmarks/results/coordination-tax.json
	php tests/assert-coordination-tax.php benchmarks/results/coordination-tax.json

bench-representation-tax-ci:
	php -d zend.assertions=1 bin/representation-tax.php --profile=probe --repetitions=1 --out=benchmarks/results/ci-representation-tax.json
	php tests/assert-representation-tax.php benchmarks/results/ci-representation-tax.json

bench-representation-tax:
	php -d zend.assertions=1 bin/representation-tax.php --profile=full --repetitions=3 --out=benchmarks/results/representation-tax.json
	php tests/assert-representation-tax.php benchmarks/results/representation-tax.json

bench-rigor-tax-ci:
	php -d zend.assertions=1 bin/rigor-tax.php --probe --out=benchmarks/results/ci-rigor-tax.json
	php tests/assert-rigor-tax.php benchmarks/results/ci-rigor-tax.json

bench-rigor-tax:
	php -d zend.assertions=1 bin/rigor-tax.php --out=benchmarks/results/rigor-tax.json
	php tests/assert-rigor-tax.php benchmarks/results/rigor-tax.json

bench-observation-tax:
	php bin/observation-tax.php --profile=full --repetitions=5 --iterations=20000 --out=benchmarks/results/observation-tax.json
	php tests/assert-observation-tax.php benchmarks/results/observation-tax.json

bench-observation-tax-ci:
	php bin/observation-tax.php --profile=probe --repetitions=1 --iterations=2000 --out=benchmarks/results/ci-observation-tax.json
	php tests/assert-observation-tax.php benchmarks/results/ci-observation-tax.json

bench-guarantee-propagation-ci:
	php -d zend.assertions=1 bin/guarantee-propagation.php --probe --out=benchmarks/results/ci-guarantee-propagation.json
	php tests/assert-guarantee-propagation.php benchmarks/results/ci-guarantee-propagation.json

bench-guarantee-propagation:
	php -d zend.assertions=1 bin/guarantee-propagation.php --out=benchmarks/results/guarantee-propagation.json
	php tests/assert-guarantee-propagation.php benchmarks/results/guarantee-propagation.json

bench-concurrency-tax-ci:
	docker run --rm --ulimit nofile=65536:65536 -v "$$(pwd):/app" -w /app -e HWXP_RUNTIME_IMAGE=php:8.6.1-cli-bookworm@sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8 php:8.6.1-cli-bookworm@sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8 php bin/concurrency-tax.php --sizes=32,128 --active=16 --waves=2 --idle-rounds=2 --churn-rounds=1 --churn-count=8 --repetitions=1 --out=benchmarks/results/ci-concurrency-tax.json
	php tests/assert-concurrency-tax.php benchmarks/results/ci-concurrency-tax.json

bench-concurrency-tax:
	docker run --rm --ulimit nofile=65536:65536 -v "$$(pwd):/app" -w /app -e HWXP_RUNTIME_IMAGE=php:8.5.14-cli-bookworm@sha256:a46a30aa1caf32c10565e24aba8c311842c48befea929bfe8881f4aaa6dd056d php:8.5.14-cli-bookworm@sha256:a46a30aa1caf32c10565e24aba8c311842c48befea929bfe8881f4aaa6dd056d php bin/concurrency-tax.php --variants=stream-select --sizes=64,256,448,1024 --active=32 --waves=5 --idle-rounds=5 --churn-rounds=3 --churn-count=16 --repetitions=3 --out=benchmarks/results/concurrency-tax-php85-stream-select.json
	php tests/assert-concurrency-tax.php benchmarks/results/concurrency-tax-php85-stream-select.json
	docker run --rm --ulimit nofile=65536:65536 -v "$$(pwd):/app" -w /app -e HWXP_RUNTIME_IMAGE=php:8.6.1-cli-bookworm@sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8 php:8.6.1-cli-bookworm@sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8 php bin/concurrency-tax.php --sizes=64,256,448,1024 --active=32 --waves=5 --idle-rounds=5 --churn-rounds=3 --churn-count=16 --repetitions=3 --out=benchmarks/results/concurrency-tax-php86.json
	php tests/assert-concurrency-tax.php benchmarks/results/concurrency-tax-php86.json

bench-concurrency-economics-ci:
	docker run --rm --ulimit nofile=65536:65536 -v "$$(pwd):/app" -w /app -e HWXP_RUNTIME_IMAGE=php:8.6.1-cli-bookworm@sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8 php:8.6.1-cli-bookworm@sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8 php bin/concurrency-economics.php --sizes=32,128 --activity-denominators=16,1 --lifetimes=4,1 --cycles=4 --idle-waits=1 --repetitions=1 --out=benchmarks/results/ci-concurrency-economics.json
	php tests/assert-concurrency-economics.php benchmarks/results/ci-concurrency-economics.json

bench-concurrency-economics:
	docker run --rm --ulimit nofile=65536:65536 -v "$$(pwd):/app" -w /app -e HWXP_RUNTIME_IMAGE=php:8.6.1-cli-bookworm@sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8 php:8.6.1-cli-bookworm@sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8 php bin/concurrency-economics.php --sizes=64,256,448,1024 --activity-denominators=16,4,1 --lifetimes=64,8,1 --cycles=16 --idle-waits=2 --repetitions=3 --out=benchmarks/results/concurrency-economics-php86.json
	php tests/assert-concurrency-economics.php benchmarks/results/concurrency-economics-php86.json


bootgly-php86-image:
	docker build -t heavy-world-php86-bootgly:1 -f experiments/bootgly-concurrency/php86.Dockerfile experiments/bootgly-concurrency

bench-bootgly-concurrency-ci: bootgly-php86-image
	cd experiments/bootgly-concurrency && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	rm -f benchmarks/results/ci-bootgly-concurrency.json.next
	docker run --rm --user "$$(id -u):$$(id -g)" --ulimit nofile=65536:65536 -v "$$(pwd):/app" -w /app -e HWXP_RUNTIME_IMAGE=heavy-world-php86-bootgly:1 heavy-world-php86-bootgly:1 php bin/bootgly-concurrency.php --sizes=32,128 --cycles=8 --idle-ms=100 --repetitions=1 --timeout-ms=5000 --out=benchmarks/results/ci-bootgly-concurrency.json.next
	php tests/assert-bootgly-concurrency.php benchmarks/results/ci-bootgly-concurrency.json.next
	mv benchmarks/results/ci-bootgly-concurrency.json.next benchmarks/results/ci-bootgly-concurrency.json

bench-bootgly-concurrency: bootgly-php86-image
	cd experiments/bootgly-concurrency && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	rm -f benchmarks/results/bootgly-concurrency-php86.json.next
	docker run --rm --user "$$(id -u):$$(id -g)" --ulimit nofile=65536:65536 -v "$$(pwd):/app" -w /app -e HWXP_RUNTIME_IMAGE=heavy-world-php86-bootgly:1 heavy-world-php86-bootgly:1 php bin/bootgly-concurrency.php --sizes=64,256,448 --cycles=32 --idle-ms=250 --repetitions=3 --timeout-ms=5000 --out=benchmarks/results/bootgly-concurrency-php86.json.next
	php tests/assert-bootgly-concurrency.php benchmarks/results/bootgly-concurrency-php86.json.next
	mv benchmarks/results/bootgly-concurrency-php86.json.next benchmarks/results/bootgly-concurrency-php86.json

real-site-php86-image:
	docker build -t heavy-world-php86-real-site:1 -f experiments/real-site-concurrency/php86.Dockerfile experiments/real-site-concurrency

bench-real-site-concurrency-ci: real-site-php86-image
	cd experiments/real-site-concurrency && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	php bin/real-site-setup.php
	rm -f benchmarks/results/ci-real-site-concurrency.json.next
	php bin/real-site-concurrency.php --duration=0.5 --concurrencies=1,8 --workloads=static,read,write,wait --repetitions=1 --base-port=$(REAL_SITE_BASE_PORT) --postgres-container=$(REAL_SITE_POSTGRES_CONTAINER) --out=benchmarks/results/ci-real-site-concurrency.json.next
	php tests/assert-real-site-concurrency.php benchmarks/results/ci-real-site-concurrency.json.next
	mv benchmarks/results/ci-real-site-concurrency.json.next benchmarks/results/ci-real-site-concurrency.json

bench-real-site-concurrency: real-site-php86-image
	cd experiments/real-site-concurrency && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	php bin/real-site-setup.php
	rm -f benchmarks/results/real-site-concurrency-php86.json.next
	php bin/real-site-concurrency.php --duration=2 --concurrencies=1,8,32 --workloads=static,read,write,wait --repetitions=3 --base-port=$(REAL_SITE_BASE_PORT) --postgres-container=$(REAL_SITE_POSTGRES_CONTAINER) --out=benchmarks/results/real-site-concurrency-php86.json.next
	php tests/assert-real-site-concurrency.php benchmarks/results/real-site-concurrency-php86.json.next
	mv benchmarks/results/real-site-concurrency-php86.json.next benchmarks/results/real-site-concurrency-php86.json

bench-real-workload-transfer-ci: real-site-php86-image
	cd experiments/real-site-concurrency && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	php bin/real-site-setup.php
	rm -f benchmarks/results/ci-real-workload-transfer.json.next
	php bin/real-site-concurrency.php --suite=real-workload-transfer --phase=phase-d2-real-workload-transfer --duration=0.5 --concurrencies=8 --workloads=mixed --runtimes=fpm-pdo@4,bootgly-pdo@4,fpm-pdo@32,bootgly-pdo@32,amphp-pdo,amphp-kinetis,hibla --repetitions=1 --fpm-workers=4 --bootgly-workers=4 --server-cpus=1 --base-port=$(REAL_WORKLOAD_BASE_PORT) --postgres-container=$(REAL_SITE_POSTGRES_CONTAINER) --out=benchmarks/results/ci-real-workload-transfer.json.next
	php tests/assert-real-site-concurrency.php benchmarks/results/ci-real-workload-transfer.json.next
	mv benchmarks/results/ci-real-workload-transfer.json.next benchmarks/results/ci-real-workload-transfer.json

bench-real-workload-transfer: real-site-php86-image
	cd experiments/real-site-concurrency && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	php bin/real-site-setup.php
	rm -f benchmarks/results/real-workload-transfer-php86.json.next
	php bin/real-site-concurrency.php --suite=real-workload-transfer --phase=phase-d2-real-workload-transfer --duration=2 --concurrencies=8,32,64 --workloads=mixed --runtimes=fpm-pdo@4,bootgly-pdo@4,fpm-pdo@32,bootgly-pdo@32,amphp-pdo,amphp-kinetis,hibla --repetitions=3 --fpm-workers=4 --bootgly-workers=4 --server-cpus=1 --base-port=$(REAL_WORKLOAD_BASE_PORT) --postgres-container=$(REAL_SITE_POSTGRES_CONTAINER) --out=benchmarks/results/real-workload-transfer-php86.json.next
	php tests/assert-real-site-concurrency.php benchmarks/results/real-workload-transfer-php86.json.next
	mv benchmarks/results/real-workload-transfer-php86.json.next benchmarks/results/real-workload-transfer-php86.json

bench-kaly-portability-ci: real-site-php86-image
	cd experiments/real-site-concurrency && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	cd experiments/real-site-concurrency/kaly-app && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	php bin/real-site-setup.php
	php bin/kaly-portability-surface.php benchmarks/results/ci-kaly-portability-surface.json >/dev/null
	php tests/assert-kaly-portability-surface.php benchmarks/results/ci-kaly-portability-surface.json
	docker run --rm --network host -e HEAVY_WORLD_DSN -e HEAVY_WORLD_USER -e HEAVY_WORLD_PASSWORD -v "$$(pwd):/app" -w /app heavy-world-php86-real-site:1 php bin/kaly-portability-isolation.php --driver=hibla --out=benchmarks/results/ci-kaly-portability-isolation.json >/dev/null
	php tests/assert-kaly-portability-isolation.php benchmarks/results/ci-kaly-portability-isolation.json
	rm -f benchmarks/results/ci-kaly-portability.json.next
	php bin/real-site-concurrency.php --suite=kaly-portability --phase=phase-e-application-portability --duration=0.5 --concurrencies=8 --workloads=mixed --runtimes=hibla,kaly-fpm-pdo@4,kaly-fpm-pdo@32,kaly-hibla-pdo,kaly-hibla-pg --repetitions=1 --fpm-workers=4 --server-cpus=1 --base-port=$(KALY_PORTABILITY_BASE_PORT) --postgres-container=$(REAL_SITE_POSTGRES_CONTAINER) --out=benchmarks/results/ci-kaly-portability.json.next
	php tests/assert-real-site-concurrency.php benchmarks/results/ci-kaly-portability.json.next
	mv benchmarks/results/ci-kaly-portability.json.next benchmarks/results/ci-kaly-portability.json
	rm -f benchmarks/results/ci-kaly-portability-static.json.next
	php bin/real-site-concurrency.php --suite=kaly-portability-static --phase=phase-e-application-portability-static-control --duration=0.5 --concurrencies=8 --workloads=static --runtimes=hibla,kaly-fpm-pdo@4,kaly-fpm-pdo@32,kaly-hibla-pdo,kaly-hibla-pg --repetitions=1 --fpm-workers=4 --server-cpus=1 --base-port=$(KALY_PORTABILITY_BASE_PORT) --postgres-container=$(REAL_SITE_POSTGRES_CONTAINER) --out=benchmarks/results/ci-kaly-portability-static.json.next
	php tests/assert-real-site-concurrency.php benchmarks/results/ci-kaly-portability-static.json.next
	mv benchmarks/results/ci-kaly-portability-static.json.next benchmarks/results/ci-kaly-portability-static.json
	rm -f benchmarks/results/ci-kaly-portability-fpm-static-control.json.next
	php bin/real-site-concurrency.php --suite=kaly-portability-fpm-static-control --phase=phase-e-application-portability-fpm-static-control --duration=0.5 --concurrencies=32 --workloads=static --runtimes=fpm-pdo@4,fpm-pdo@32 --repetitions=1 --fpm-workers=4 --server-cpus=1 --base-port=$(KALY_PORTABILITY_BASE_PORT) --postgres-container=$(REAL_SITE_POSTGRES_CONTAINER) --out=benchmarks/results/ci-kaly-portability-fpm-static-control.json.next
	php tests/assert-real-site-concurrency.php benchmarks/results/ci-kaly-portability-fpm-static-control.json.next
	mv benchmarks/results/ci-kaly-portability-fpm-static-control.json.next benchmarks/results/ci-kaly-portability-fpm-static-control.json

bench-kaly-portability: real-site-php86-image
	cd experiments/real-site-concurrency && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	cd experiments/real-site-concurrency/kaly-app && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	php bin/real-site-setup.php
	php bin/kaly-portability-surface.php benchmarks/results/kaly-portability-surface.json >/dev/null
	php tests/assert-kaly-portability-surface.php benchmarks/results/kaly-portability-surface.json
	docker run --rm --network host -e HEAVY_WORLD_DSN -e HEAVY_WORLD_USER -e HEAVY_WORLD_PASSWORD -v "$$(pwd):/app" -w /app heavy-world-php86-real-site:1 php bin/kaly-portability-isolation.php --driver=hibla --out=benchmarks/results/kaly-portability-isolation-php86.json >/dev/null
	php tests/assert-kaly-portability-isolation.php benchmarks/results/kaly-portability-isolation-php86.json
	rm -f benchmarks/results/kaly-portability-php86.json.next
	php bin/real-site-concurrency.php --suite=kaly-portability --phase=phase-e-application-portability --duration=2 --concurrencies=8,32,64 --workloads=mixed --runtimes=hibla,kaly-fpm-pdo@4,kaly-fpm-pdo@32,kaly-hibla-pdo,kaly-hibla-pg --repetitions=3 --fpm-workers=4 --server-cpus=1 --base-port=$(KALY_PORTABILITY_BASE_PORT) --postgres-container=$(REAL_SITE_POSTGRES_CONTAINER) --out=benchmarks/results/kaly-portability-php86.json.next
	php tests/assert-real-site-concurrency.php benchmarks/results/kaly-portability-php86.json.next
	mv benchmarks/results/kaly-portability-php86.json.next benchmarks/results/kaly-portability-php86.json
	rm -f benchmarks/results/kaly-portability-static-php86.json.next
	php bin/real-site-concurrency.php --suite=kaly-portability-static --phase=phase-e-application-portability-static-control --duration=2 --concurrencies=8,32,64 --workloads=static --runtimes=hibla,kaly-fpm-pdo@4,kaly-fpm-pdo@32,kaly-hibla-pdo,kaly-hibla-pg --repetitions=3 --fpm-workers=4 --server-cpus=1 --base-port=$(KALY_PORTABILITY_BASE_PORT) --postgres-container=$(REAL_SITE_POSTGRES_CONTAINER) --out=benchmarks/results/kaly-portability-static-php86.json.next
	php tests/assert-real-site-concurrency.php benchmarks/results/kaly-portability-static-php86.json.next
	mv benchmarks/results/kaly-portability-static-php86.json.next benchmarks/results/kaly-portability-static-php86.json
	rm -f benchmarks/results/kaly-portability-fpm-static-control-php86.json.next
	php bin/real-site-concurrency.php --suite=kaly-portability-fpm-static-control --phase=phase-e-application-portability-fpm-static-control --duration=2 --concurrencies=32,64 --workloads=static --runtimes=fpm-pdo@4,fpm-pdo@32 --repetitions=3 --fpm-workers=4 --server-cpus=1 --base-port=$(KALY_PORTABILITY_BASE_PORT) --postgres-container=$(REAL_SITE_POSTGRES_CONTAINER) --out=benchmarks/results/kaly-portability-fpm-static-control-php86.json.next
	php tests/assert-real-site-concurrency.php benchmarks/results/kaly-portability-fpm-static-control-php86.json.next
	mv benchmarks/results/kaly-portability-fpm-static-control-php86.json.next benchmarks/results/kaly-portability-fpm-static-control-php86.json

bench-native-runtime-economics-ci: real-site-php86-image
	cd experiments/real-site-concurrency && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	cd experiments/real-site-concurrency/kaly-app && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	php bin/real-site-setup.php
	rm -f benchmarks/results/ci-native-runtime-economics.json.next
	php bin/real-site-concurrency.php --suite=native-runtime-economics --phase=phase-f-native-runtime-economics --duration=0.5 --concurrencies=8 --workloads=static,read,wait --runtimes=kaly-native-pdo,kaly-bootgly-pdo,kaly-bootgly-pdo@4,kaly-hibla-pdo,kaly-fpm-pdo@4 --repetitions=1 --fpm-workers=4 --server-cpus=1 --base-port=$(NATIVE_RUNTIME_BASE_PORT) --postgres-container=$(REAL_SITE_POSTGRES_CONTAINER) --out=benchmarks/results/ci-native-runtime-economics.json.next
	php tests/assert-real-site-concurrency.php benchmarks/results/ci-native-runtime-economics.json.next
	mv benchmarks/results/ci-native-runtime-economics.json.next benchmarks/results/ci-native-runtime-economics.json

bench-native-runtime-economics: real-site-php86-image
	cd experiments/real-site-concurrency && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	cd experiments/real-site-concurrency/kaly-app && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	php bin/real-site-setup.php
	rm -f benchmarks/results/native-runtime-economics-php86.json.next
	php bin/real-site-concurrency.php --suite=native-runtime-economics --phase=phase-f-native-runtime-economics --duration=2 --concurrencies=8 --workloads=static,read,wait --runtimes=kaly-native-pdo,kaly-bootgly-pdo,kaly-bootgly-pdo@4,kaly-hibla-pdo,kaly-fpm-pdo@4 --repetitions=3 --fpm-workers=4 --server-cpus=1 --base-port=$(NATIVE_RUNTIME_BASE_PORT) --postgres-container=$(REAL_SITE_POSTGRES_CONTAINER) --out=benchmarks/results/native-runtime-economics-php86.json.next
	php tests/assert-real-site-concurrency.php benchmarks/results/native-runtime-economics-php86.json.next
	mv benchmarks/results/native-runtime-economics-php86.json.next benchmarks/results/native-runtime-economics-php86.json

test-moving-world-cleanup:
	php tests/assert-moving-world-cleanup.php

test-reference-artifact-adapter:
	php tests/assert-reference-artifact-adapter.php

test-concurrent-development-artifact:
	php tests/assert-concurrent-development.php

test-concurrent-development-matrix:
	php tests/assert-concurrent-development-matrix.php

qualify-concurrent-development:
	php experiments/concurrent-development/qualify.php

probe-concurrent-development:
	php experiments/concurrent-development/probe.php

matrix-concurrent-development:
	php experiments/concurrent-development/matrix.php --repetitions=3 --workflows=A,B,C,D,Dx --out=benchmarks/results/concurrent-development-matrix.json

bench-concurrent-development-ci:
	php experiments/concurrent-development/qualify.php --run=ciq --out=benchmarks/results/ci-concurrent-development-qualification.json
	php experiments/concurrent-development/probe.php --run=cip --out=benchmarks/results/ci-concurrent-development-probe.json
	php tests/assert-concurrent-development.php benchmarks/results/ci-concurrent-development-qualification.json benchmarks/results/ci-concurrent-development-probe.json
	php experiments/concurrent-development/matrix.php --run=cim --repetitions=1 --workflows=A,B,C,D,Dx --out=benchmarks/results/ci-concurrent-development-matrix.json
	php tests/assert-concurrent-development-matrix.php benchmarks/results/ci-concurrent-development-matrix.json --expected-repetitions=1
	php tests/assert-concurrent-development-matrix.php

bench-moving-world-ci: test-moving-world-cleanup test-reference-artifact-adapter
	php experiments/moving-world/measure.php --profile=probe --iterations=1 --sessions=2 --out=benchmarks/results/ci-moving-world.json
	php tests/assert-moving-world.php benchmarks/results/ci-moving-world.json

bench-moving-world:
	php experiments/moving-world/measure.php --profile=small --iterations=3 --sessions=2 --out=benchmarks/results/moving-world.json
	php tests/assert-moving-world.php benchmarks/results/moving-world.json

bench-cross-restoration:
	php bin/restoration-variants.php --out=benchmarks/results/cross-process-restoration-variants.json
	php tests/assert-restoration-variant-benchmark.php benchmarks/results/cross-process-restoration-variants.json

bench-cross-restoration-heavy:
	php bin/restoration-variants.php --profiles=heavy --cycles=3 --out=benchmarks/results/cross-process-restoration-variants-heavy.json
	php tests/assert-restoration-variant-benchmark.php benchmarks/results/cross-process-restoration-variants-heavy.json

bench-cross-browser:
	node benchmarks/cross-process/browser-matrix.mjs --iterations=3 --scenarios=4 --profile=probe --out=benchmarks/results/cross-process-browser-matrix.json

bench-cross-dirty:
	php bin/dirty-overhead.php --out=benchmarks/results/cross-process-dirty-overhead-before-trigger.json

test-runtime-shift:
	php bin/runtime-shift-setup.php
	node --check bin/runtime-shift-saturation-client.mjs
	node tests/test-runtime-shift-saturation-client.mjs
	php -d zend.assertions=1 tests/runtime-shift-reset-contracts.php
	php -d zend.assertions=1 tests/runtime-shift-worker-replacement.php
	php -d zend.assertions=1 experiments/runtime-shift/probes/isolation.php --out=benchmarks/results/runtime-shift-isolation.json
	php tests/assert-runtime-shift-isolation.php benchmarks/results/runtime-shift-isolation.json
	php -d zend.assertions=1 bin/runtime-shift-strategies.php --requests=60 --out=benchmarks/results/runtime-shift-strategies.json
	php tests/assert-runtime-shift-strategies.php benchmarks/results/runtime-shift-strategies.json

test-runtime-shift-ci: test-runtime-shift

probe-runtime-isolation:
	php bin/runtime-shift-setup.php
	php -d zend.assertions=1 experiments/runtime-shift/probes/isolation.php --out=benchmarks/results/runtime-shift-isolation.json
	php tests/assert-runtime-shift-isolation.php benchmarks/results/runtime-shift-isolation.json

bench-runtime-shift:
	php bin/runtime-shift-download-runtimes.php
	php bin/runtime-shift-setup.php
	php bin/runtime-shift-matrix.php --requests=36 --out=benchmarks/results/runtime-shift-matrix.json
	php tests/assert-runtime-shift-matrix.php benchmarks/results/runtime-shift-matrix.json
	php tests/runtime-shift-worker-supervision.php benchmarks/results/runtime-shift-worker-supervision.json

bench-runtime-amortization:
	php bin/runtime-shift-download-runtimes.php
	php bin/runtime-shift-amortization.php --requests=100 --size=50 --out=benchmarks/results/runtime-shift-amortization.json

probe-runtime-persistent-pdo:
	php bin/runtime-shift-setup.php
	php bin/runtime-shift-persistent-pdo.php benchmarks/results/runtime-shift-persistent-pdo.json

bench-runtime-longevity:
	php bin/runtime-shift-download-runtimes.php
	php bin/runtime-shift-setup.php
	for count in 100 1000 10000; do \
		php bin/runtime-shift-matrix.php --runtimes=r4,r6 --requests=$$count --omit-responses --out=benchmarks/results/runtime-shift-longevity-$$count.json || exit 1; \
		php tests/assert-runtime-shift-longevity.php benchmarks/results/runtime-shift-longevity-$$count.json || exit 1; \
	done

bench-runtime-concurrency:
	php bin/runtime-shift-download-runtimes.php
	php bin/runtime-shift-concurrency.php --requests=96 --out=benchmarks/results/runtime-shift-concurrency.json
	php tests/assert-runtime-shift-concurrency.php benchmarks/results/runtime-shift-concurrency.json

bench-runtime-saturation:
	php bin/runtime-shift-download-runtimes.php
	php bin/runtime-shift-saturation.php --duration=2 --concurrencies=1,4,16 --workloads=w0,w2,w3 --repetitions=3 --out=benchmarks/results/runtime-shift-saturation.json
	php tests/assert-runtime-shift-saturation.php benchmarks/results/runtime-shift-saturation.json

probe-native-poll-kaly: real-site-php86-image
	cd experiments/real-site-concurrency/kaly-app && COMPOSER_IGNORE_PLATFORM_REQ=php composer install --no-interaction --prefer-dist
	php bin/real-site-setup.php
	rm -f benchmarks/results/native-poll-kaly-prototype.json.next
	@set -e; \
	docker rm -f heavy-world-native-poll-prototype >/dev/null 2>&1 || true; \
	docker run -d --name heavy-world-native-poll-prototype --network host -e HEAVY_WORLD_DSN -e HEAVY_WORLD_USER -e HEAVY_WORLD_PASSWORD -v "$$(pwd):/app" -w /app/experiments/real-site-concurrency heavy-world-php86-real-site:1 php -d opcache.enable_cli=1 -d opcache.jit=disable -d zend.assertions=-1 servers/native-poll-kaly.php --port=18301 --send-buffer=4096 >/dev/null; \
	sleep 1; \
	status=0; \
	python3 experiments/real-site-concurrency/probe-native-poll.py --port=18301 --out=benchmarks/results/native-poll-kaly-prototype.json.next >/dev/null || status=$$?; \
	docker rm -f heavy-world-native-poll-prototype >/dev/null 2>&1 || true; \
	exit $$status
	mv benchmarks/results/native-poll-kaly-prototype.json.next benchmarks/results/native-poll-kaly-prototype.json

lint:
	find src fixtures tests bin static experiments -path '*/vendor' -prune -o -name '*.php' -print0 | xargs -0 -n1 php -l

analyze:
	php vendor/bin/mago analyze --minimum-fail-level warning

check: lint analyze test-c test-committed test-failure-matrix test-cross-dirty test-transaction-cost test-restoration-variants test-restoration-sequences test-restoration-concurrency

check-cross: check test-cross-browser test-cross-browser-strategies test-cross-browser-shuffle test-cross-negative test-cross-retry test-cross-ordering

bench-parallel-e2e-ci:
	php bin/parallel-e2e.php --scenarios=4 --latency-ms=1 --out=benchmarks/results/ci-parallel-e2e.json
	php tests/assert-parallel-e2e.php benchmarks/results/ci-parallel-e2e.json

bench-parallel-e2e:
	php bin/parallel-e2e.php --scenarios=12 --replications=3 --out=benchmarks/results/parallel-e2e.json
	php tests/assert-parallel-e2e.php benchmarks/results/parallel-e2e.json
