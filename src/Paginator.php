<?php

declare(strict_types=1);

namespace SMounters\Billing;

use Generator;
use SMounters\Billing\Gen\Common\ListResult;

final class Paginator
{
    public const MAX_OFFSET = 10000;

    /**
     * Every item of a list, page after page: Paginator::iterate($client->customers()->listCustomers(...), $request).
     * Offset lists (the response has page.total) advance by offset, keyset lists follow nextToken.
     *
     * @param callable(array<string, mixed>): Dto $list
     * @param Dto|array<array-key, mixed>|null $request
     * @return Generator<int, mixed>
     */
    public static function iterate(callable $list, Dto|array|null $request = null): Generator
    {
        /** @var array<string, mixed> $base */
        $base = $request instanceof Dto ? $request->jsonSerialize() : ($request ?? []);
        $query = is_array($base['query'] ?? null) ? $base['query'] : [];
        $page = is_array($query['page'] ?? null) ? $query['page'] : [];
        $i = 0;
        while (true) {
            $base['query'] = ['page' => $page] + $query;
            $response = get_object_vars($list($base));
            $items = is_array($response['items'] ?? null) ? $response['items'] : [];
            foreach ($items as $item) {
                yield $i++ => $item;
            }
            $result = $response['result'] ?? null;
            $info = $result instanceof ListResult ? $result->page : null;
            if ($info !== null && $info->total !== null) {
                $offset = (Wire::int($page, 'offset') ?? 0) + count($items);
                if ($items === [] || $offset >= $info->total || $offset > self::MAX_OFFSET) {
                    return;
                }
                $page['offset'] = $offset;
            } elseif ($info !== null && $info->nextToken !== null && $info->nextToken !== '') {
                $page['token'] = $info->nextToken;
            } else {
                return;
            }
        }
    }
}
