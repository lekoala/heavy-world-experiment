<?php

declare(strict_types=1);

namespace HeavyWorld\ScopedCache;

/**
 * Scoped-cache invalidation policies compared by the C1 correctness matrix.
 */
enum CachePolicy: string
{
    /** S0 — no additional cache. */
    case None = 's0';
    /** S1 — scoped cache without invalidation. Intentional negative control. */
    case NoInvalidation = 's1';
    /** S2 — cache only explicitly stable facts. */
    case StableOnly = 's2';
    /** S3 — targeted invalidation on mutation. */
    case Targeted = 's3';
    /** S4 — coarse invalidation of the relevant namespace. */
    case Coarse = 's4';
    /** S5 — transaction-aware invalidation and disposal. */
    case TransactionAware = 's5';
}
