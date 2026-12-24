<?php

declare(strict_types=1);

namespace App;

use Crab\Contracts\Database\Database;
use Crab\Http\HttpException;

final readonly class Products
{
    public function __construct(
        private Database $db,
    ) {}

    /** @return array<string, mixed> */
    public function show(int $id): array
    {
        return $this->db->table('products')->select('id', 'name', 'price', 'stock')->where('id', $id)->first()
            ?? throw new HttpException(404, 'Not found.');
    }

    /** @return list<array<string, mixed>> */
    public function category(int $id): array
    {
        return $this->db->table('products')->select('id', 'name', 'price', 'stock')->where('category', $id)->orderBy('id')->limit(20)->get();
    }
}
