<?php

declare(strict_types=1);

namespace HeavyWorld\DiCost;

use RuntimeException;

/**
 * Generates synthetic service graphs as real PHP classes, plus a compiled
 * resolver for the same graph. The generated constructors increment the
 * shared instantiation registry, so constructor executions are structural
 * evidence rather than timing inference.
 *
 * Graph shapes:
 *  - chain: S1 <- S2 <- ... <- Sn (deep resolution)
 *  - star: one root depending on every leaf (wide resolution)
 *  - mixed: layers of ~5 nodes, each depending on two nodes of the layer below
 *
 * @internal experiment-local
 */
final class GraphGenerator
{
    /**
     * @return array{dir:string, root:string, services:list<string>, edges:array<string,list<string>>, compiled:string}
     */
    public static function generate(string $shape, int $size, string $namespace): array
    {
        if (!in_array($shape, ['chain', 'star', 'mixed'], true) || $size < 2 || $size > 500) {
            throw new RuntimeException('Unsupported graph specification');
        }
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $namespace)) {
            throw new RuntimeException('Invalid namespace segment');
        }
        $dir = sys_get_temp_dir() . '/dicost-' . $namespace;
        if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
            throw new RuntimeException('Cannot create graph directory');
        }

        $services = [];
        for ($i = 1; $i <= $size; $i++) {
            $services[] = $namespace . '\\S' . $i;
        }

        // Dependency edges: service => its constructor dependencies.
        $edges = [];
        foreach ($services as $index => $service) {
            $n = $index + 1;
            $deps = match ($shape) {
                'chain' => $n < $size ? [$services[$index + 1]] : [],
                'star' => $n === 1 ? array_slice($services, 1) : [],
                'mixed' => self::mixedDeps($services, $index),
            };
            $edges[$service] = $deps;
        }

        /** @var array<string,list<string>> $edges */
        foreach ($services as $service) {
            $short = substr($service, strrpos($service, '\\') + 1);
            $deps = $edges[$service];
            $params = [];
            $assigns = [];
            foreach ($deps as $k => $dep) {
                $params[] = 'public readonly \\' . $dep . ' $d' . $k;
                $assigns[] = '$d' . $k;
            }
            $code = '<?php namespace ' . $namespace . ";\n"
                . 'class ' . $short . " {\n"
                . '    public function __construct(' . implode(', ', $params) . ") {\n"
                . '        \HeavyWorld\DiCost\InstantiationRegistry::increment();' . "\n"
                . "    }\n"
                . "}\n";
            file_put_contents($dir . '/' . $short . '.php', $code);
        }

        // Compiled resolver: direct instantiation in dependency order, the way
        // a compiled container would emit it. Shared semantics: one instance
        // per service per compiled-container instance.
        $order = self::topologicalOrder($edges);
        $lines = [];
        foreach ($order as $service) {
            $short = substr($service, strrpos($service, '\\') + 1);
            $args = [];
            foreach ($edges[$service] as $k => $dep) {
                $depShort = substr($dep, strrpos($dep, '\\') + 1);
                $args[] = '$this->i' . $depShort;
            }
            $lines[] = '        $this->i' . $short . ' = new \\' . $service . '(' . implode(', ', $args) . ');';
        }
        $rootShort = substr($services[0], strrpos($services[0], '\\') + 1);
        $compiledCode = '<?php namespace ' . $namespace . ";\n"
            . "class Compiled {\n"
            . implode('', array_map(static fn(string $s): string => '    private ?object $i' . substr($s, strrpos($s, '\\') + 1) . " = null;\n", array_reverse($order)))
            . "    public function build(): object {\n"
            . implode("\n", $lines) . "\n"
            . '        return $this->i' . $rootShort . ";\n"
            . "    }\n"
            . "}\n";
        file_put_contents($dir . '/Compiled.php', $compiledCode);

        foreach (glob($dir . '/*.php') ?: [] as $file) {
            require_once $file;
        }

        return [
            'dir' => $dir,
            'root' => $services[0],
            'services' => $services,
            'edges' => $edges,
            'compiled' => $namespace . '\\Compiled',
        ];
    }

    /**
     * Semantic fixture family: services exercising binding features rather
     * than pure autowiring. Layout per 40-service family:
     *  - P1..P10 plain autowired leaves,
     *  - B1..B10 implementations of interfaces IB1..IB10, each depending on one P,
     *  - C1..C10 scalar-configured services (string constructor parameter) depending on one B implementation,
     *  - F1..F10 factory-built services depending on one C,
     *  - root R depending on F1..F3, IB1, IB2 and C4.
     *
     * @return array{dir:string,root:string,interfaces:array<string,string>,scalars:array<string,string>,factories:list<string>,transientCandidates:list<string>,services:list<string>}
     */
    public static function generateSemantic(string $namespace): array
    {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $namespace)) {
            throw new \RuntimeException('Invalid namespace');
        }
        $dir = sys_get_temp_dir() . '/dicost-' . $namespace;
        if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
            throw new \RuntimeException('Cannot create semantic directory');
        }
        $write = static function (string $short, string $code) use ($dir): void {
            file_put_contents($dir . '/' . $short . '.php', $code);
        };
        $services = [];
        $interfaces = [];
        $scalars = [];
        $factories = [];

        for ($i = 1; $i <= 10; $i++) {
            $write('P' . $i, '<?php namespace ' . $namespace . ";\nclass P$i {\n    public function __construct() {\n        \\HeavyWorld\\DiCost\\InstantiationRegistry::increment();\n    }\n}\n");
            $services[] = $namespace . '\\P' . $i;
        }
        for ($i = 1; $i <= 10; $i++) {
            $write('IB' . $i, '<?php namespace ' . $namespace . ";\ninterface IB$i {}\n");
            $p = (($i - 1) % 10) + 1;
            $write('B' . $i, '<?php namespace ' . $namespace . ";\nclass B$i implements IB$i {\n    public function __construct(public readonly \\{$namespace}\\P$p \$d0) {\n        \\HeavyWorld\\DiCost\\InstantiationRegistry::increment();\n    }\n}\n");
            $interfaces[$namespace . '\\IB' . $i] = $namespace . '\\B' . $i;
            $services[] = $namespace . '\\B' . $i;
        }
        for ($i = 1; $i <= 10; $i++) {
            $b = (($i - 1) % 10) + 1;
            $write('C' . $i, '<?php namespace ' . $namespace . ";\nclass C$i {\n    public function __construct(public readonly \\{$namespace}\\IB$b \$d0, public readonly string \$config) {\n        \\HeavyWorld\\DiCost\\InstantiationRegistry::increment();\n    }\n}\n");
            $scalars[$namespace . '\\C' . $i] = 'config-' . $i;
            $services[] = $namespace . '\\C' . $i;
        }
        for ($i = 1; $i <= 10; $i++) {
            $c = (($i - 1) % 10) + 1;
            // Factory-built: constructor is not autowirable (custom creation logic required).
            $write('F' . $i, '<?php namespace ' . $namespace . ";\nclass F$i {\n    private function __construct(public readonly \\{$namespace}\\C$c \$d0) {\n        \\HeavyWorld\\DiCost\\InstantiationRegistry::increment();\n    }\n    public static function create(\\{$namespace}\\C$c \$d0): self {\n        return new self(\$d0);\n    }\n}\n");
            $factories[] = $namespace . '\\F' . $i;
            $services[] = $namespace . '\\F' . $i;
        }
        $write('R', '<?php namespace ' . $namespace . ";\nclass R {\n    public function __construct(\n        public readonly \\{$namespace}\\F1 \$f1,\n        public readonly \\{$namespace}\\F2 \$f2,\n        public readonly \\{$namespace}\\F3 \$f3,\n        public readonly \\{$namespace}\\IB1 \$b1,\n        public readonly \\{$namespace}\\IB2 \$b2,\n        public readonly \\{$namespace}\\C4 \$c4\n    ) {\n        \\HeavyWorld\\DiCost\\InstantiationRegistry::increment();\n    }\n}\n");
        $services[] = $namespace . '\\R';

        return [
            'dir' => $dir,
            'root' => $namespace . '\\R',
            'interfaces' => $interfaces,
            'scalars' => $scalars,
            'factories' => $factories,
            'transientCandidates' => array_slice(array_values($interfaces), 0, 3),
            'services' => $services,
        ];
    }

    /** @param list<string> $services @return list<string> */
    private static function mixedDeps(array $services, int $index): array
    {
        // Tree backbone of width 5 — node i depends on children 5i+1..5i+5 —
        // plus shared infrastructure leaves: the last three services of the
        // graph act as the db/logger/clock of a real application, depended on
        // by a third of the other services. This is the shape real dependency
        // graphs actually have: mostly tree-like, with shallow sharing of a
        // few leaf services rather than deep diamond lattices.
        $size = count($services);
        $deps = [];
        for ($k = 1; $k <= 5; $k++) {
            $child = $index * 5 + $k;
            if ($child < $size - 3) {
                $deps[] = $services[$child];
            }
        }
        // Every infrastructure leaf has a guaranteed referent in the first
        // nodes, so the whole declared graph is reachable even at small sizes;
        // wider sharing adds the realistic many-to-one infrastructure usage.
        if ($index >= 1 && $index <= 3 && $index < $size - 3) {
            $deps[] = $services[$size - 3 + $index - 1];
        }
        if ($index > 3 && $index % 3 === 0 && $index < $size - 3) {
            $deps[] = $services[$size - 3 + (intdiv($index, 3) % 3)];
        }
        return $deps;
    }

    /**
     * @param array<string,list<string>> $edges
     * @return list<string> dependencies first, root last
     */
    private static function topologicalOrder(array $edges): array
    {
        $order = [];
        $visited = [];
        $visit = static function (string $node) use (&$visit, &$order, &$visited, $edges): void {
            if (isset($visited[$node])) {
                return;
            }
            $visited[$node] = true;
            foreach ($edges[$node] ?? [] as $dep) {
                $visit($dep);
            }
            $order[] = $node;
        };
        foreach (array_keys($edges) as $node) {
            $visit($node);
        }
        return $order;
    }
}
