<?php

declare(strict_types=1);

namespace HeavyWorld\QueryCost;

/**
 * Customer order-history aggregate read. Every implementation must return the
 * identical observable structure for the same customer; the experiment varies
 * only the amount of SQL work used to produce it.
 *
 * @return array{customer:array{id:int,email:string,name:string},orders:list<array{id:int,reference:string,status:string,totalMinor:int,paymentStatus:?string,lines:list<array{productId:int,productName:string,quantity:int,unitPriceMinor:int}>}>}
 */
interface OrderHistory
{
    /** @return array<string,mixed> */
    public function history(int $customerId): array;
}
