<?php

declare(strict_types=1);

namespace HeavyWorld\RuntimeShift;

/**
 * Small representative object graph for HTTP workload W1. It is deliberately
 * local to the experiment: the precise container comparison lives in the
 * amortization harness, while this graph makes bootstrap cost visible in every
 * runtime without changing business behavior.
 */
final class RuntimeServiceGraph
{
    /** @var array<int,list<int>> */
    private array $nodes = [];

    public function __construct(RuntimeMetrics $metrics)
    {
        $metrics->measure('serviceGraphBuild', function () use ($metrics): void {
            $width = 4;
            $depth = 4;
            $count = intdiv((int) (pow($width, $depth) - 1), $width - 1);
            for ($i = 0; $i < $count; $i++) {
                $children = [];
                for ($child = 1; $child <= $width; $child++) {
                    $index = $i * $width + $child;
                    if ($index < $count) {
                        $children[] = $index;
                    }
                }
                $this->nodes[$i] = $children;
                $metrics->temporaryAllocations++;
            }
            $metrics->serviceGraphBuilds++;
            $metrics->serviceGraphNodes = $count;
        });
    }

    public function checksum(): int
    {
        $sum = 0;
        foreach ($this->nodes as $node => $children) {
            $sum = ($sum + ($node + 1) * (count($children) + 17)) % 1000003;
        }
        return $sum;
    }

    public function nodeCount(): int
    {
        return count($this->nodes);
    }
}
