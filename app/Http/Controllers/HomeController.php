<?php

namespace App\Http\Controllers;

use App\Repositories\Catalog\ProductCatalogRepository;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    public function index(ProductCatalogRepository $catalog): Response
    {
        $categories = $catalog->availableCategories();
        $priority = ['processor', 'graphics', 'motherboard', 'memory', 'storage'];

        $shoppingCategories = $categories->sortBy(function ($category) use ($priority): int {
            $position = collect($priority)->search(fn (string $name): bool => str_contains(strtolower($category->name), $name));

            return $position === false ? count($priority) : $position;
        })->take(8)->values();

        return Inertia::render('Welcome', ['shoppingCategories' => $shoppingCategories]);
    }
}
