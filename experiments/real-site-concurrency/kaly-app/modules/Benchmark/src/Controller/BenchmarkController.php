<?php

declare(strict_types=1);

namespace KalyBenchmark\Controller;

use Kaly\Core\AbstractController;
use KalyBenchmark\Repository\ProductRepository;
use Psr\Http\Message\ServerRequestInterface;

final class BenchmarkController extends AbstractController
{
    public function __construct(
        ServerRequestInterface $request,
        private readonly ProductRepository $products,
    ) {
        parent::__construct($request);
    }

    /** @return array<string,mixed> */
    public function static(): array
    {
        return ['workload' => 'static', 'sequence' => $this->sequence()];
    }

    /** @return array<string,mixed> */
    public function read(): array
    {
        $id = max(1, $this->intQuery('id', 1));
        return [
            'workload' => 'read',
            'sequence' => $this->sequence(),
            'row' => $this->products->findProduct($id),
        ];
    }

    /** @return array<string,mixed> */
    public function wait(): array
    {
        $id = max(1, $this->intQuery('id', 1));
        $waitMs = max(0, $this->intQuery('ms', 50));
        return [
            'workload' => 'wait',
            'sequence' => $this->sequence(),
            'waitMs' => $waitMs,
            'row' => $this->products->waitProduct($id, $waitMs / 1000),
        ];
    }

    /** @return array<string,mixed> */
    public function catalog(): array
    {
        return [
            'workload' => 'catalog',
            'sequence' => $this->sequence(),
            'rows' => $this->products->catalogRows($this->intQuery('category', 0) % 20),
        ];
    }

    /** @return array<string,mixed> */
    public function report(): array
    {
        return [
            'workload' => 'report',
            'sequence' => $this->sequence(),
            'rows' => $this->products->reportRows(),
        ];
    }

    /** @return array<string,mixed> */
    public function checkout(): array
    {
        $reference = $this->stringQuery('ref');
        if ($reference === '') {
            throw new \InvalidArgumentException('missing checkout reference');
        }
        $sequence = $this->sequence();
        $checkoutSequence = max(0, $this->intQuery('checkoutSeq', $sequence));
        $productCount = max(2, $this->intQuery('count', 10000));
        return ['workload' => 'checkout', 'sequence' => $sequence]
            + $this->products->checkout($reference, $checkoutSequence, $productCount);
    }

    private function sequence(): int
    {
        return $this->intQuery('seq', 0);
    }

    private function intQuery(string $name, int $default): int
    {
        $value = $this->request->getQueryParams()[$name] ?? $default;
        return is_numeric($value) ? (int) $value : $default;
    }

    private function stringQuery(string $name): string
    {
        $value = $this->request->getQueryParams()[$name] ?? '';
        return is_scalar($value) ? (string) $value : '';
    }
}
