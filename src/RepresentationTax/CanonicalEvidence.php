<?php

declare(strict_types=1);

namespace HeavyWorld\RepresentationTax;

/** Aggregation of canonical digests without dropping repetitions. */
final class CanonicalEvidence
{
    /**
     * @param array<string,list<string>> $digestsByVariant
     * @return array{digests:array<string,list<string>>,equivalent:bool,uniqueDigestCount:int}
     */
    public static function aggregate(array $digestsByVariant): array
    {
        $all = [];
        foreach ($digestsByVariant as $digests) {
            foreach ($digests as $digest) {
                $all[$digest] = true;
            }
        }
        return [
            'digests' => $digestsByVariant,
            'equivalent' => count($all) === 1,
            'uniqueDigestCount' => count($all),
        ];
    }
}
