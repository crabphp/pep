<?php

declare(strict_types=1);

use App\NewProduct;
use App\Products;
use Crab\Http\Response;
use Crab\Route;

Route::get('/hello', static fn(): array => ['message' => 'Hello, world']);
Route::get('/products', static function (): array {
    $all = [];
    for ($i = 1; $i <= 20; $i++) {
        $all[] = ['id' => $i, 'name' => "Product number {$i}", 'price' => $i * 199, 'tags' => ['new', 'category ' . $i % 5]];
    }

    return $all;
});
Route::get('/products/{id}', [Products::class, 'show']);
Route::get('/categories/{id}', [Products::class, 'category']);
Route::post('/products', static fn(NewProduct $input): Response => Response::json(
    ['id' => 21, 'name' => $input->name, 'price' => $input->price, 'tags' => $input->tags],
    201,
));
