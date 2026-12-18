# Runtime configuration templates

The executable harness renders the actual configuration files into the ignored `runtime/runtime-shift/` directory because they contain absolute local paths. These templates preserve the public topology and the exact lifecycle-relevant directives.

Ports used by the main matrix:

- `19001` nginx/PHP-FPM HTTP;
- `19101` PHP-FPM FastCGI;
- `19002` FrankenPHP classic;
- `19003` FrankenPHP worker, application rebuilt per request;
- `19004` FrankenPHP worker, persistent application;
- `19005` RoadRunner `max_jobs=1`;
- `19006` RoadRunner persistent worker.

Separate probes use disjoint port ranges. OPcache is enabled, JIT is disabled and production measurements run with `zend.assertions=-1`; the matrix responses and assertions verify those values at runtime.
