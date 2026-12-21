<?php
declare(strict_types=1);

final class LazyProbe
{
    public function __construct(public int $value = 1) {}
}
$r = new ReflectionClass(LazyProbe::class);
$builds = 0;
$proxy = $r->newLazyProxy(function (object $object) use (&$builds): LazyProbe {
    $builds++;
    Fiber::suspend();
    return new LazyProbe(42);
});
$results = [];
$fibers = [];
for ($i = 0; $i < 2; $i++) {
    $fibers[$i] = new Fiber(function () use ($proxy, &$results, $i): void {
        try {
            $results[$i] = $proxy->value;
        } catch (Throwable $e) {
            $results[$i] = get_class($e) . ': ' . $e->getMessage();
        }
    });
}
$fibers[0]->start();
echo "after first start builds=$builds\n";
$fibers[1]->start();
echo "after second start builds=$builds\n";
for ($round = 0; $round < 4; $round++) {
    foreach ($fibers as $fiber) {
        if (!$fiber->isTerminated() && $fiber->isSuspended()) {
            $fiber->resume();
        }
    }
}
var_dump($builds, $results);
