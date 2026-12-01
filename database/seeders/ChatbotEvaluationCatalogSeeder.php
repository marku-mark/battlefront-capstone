<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

class ChatbotEvaluationCatalogSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'sqlite' || Product::query()->exists()) {
            throw new LogicException('The chatbot benchmark requires an empty SQLite testing catalog.');
        }

        $this->call([BranchSeeder::class, DevelopmentChatbotKnowledgeSeeder::class]);
        $graphics = Category::factory()->create(['name' => 'Graphics Card', 'description' => null]);
        $peripherals = Category::factory()->create(['name' => 'Peripherals', 'description' => null]);
        $computers = Category::factory()->create(['name' => 'Laptops & Desktops', 'description' => null]);
        foreach ([
            ['EVAL-GPU-100', 'Benchmark Atlas GPU', $graphics, 'AMD', 4000, 10, true],
            ['EVAL-GPU-200', 'Benchmark Nova GPU', $graphics, 'Intel', 6200, 0, true],
            ['EVAL-GPU-300', 'Benchmark Retired GPU', $graphics, 'AMD', 3000, 10, false],
            ['EVAL-KB-100', 'Benchmark Pavo Wireless Keyboard', $peripherals, 'Benchmark', 900, 10, true],
            ['EVAL-LAPTOP-100', 'Benchmark Asus Laptop', $computers, 'Asus', 30000, 4, true],
            ['EVAL-LAPTOP-200', 'Benchmark Acer Laptop', $computers, 'Acer', 25000, 6, true],
        ] as [$code, $name, $category, $brand, $price, $quantity, $active]) {
            Product::factory()->for($category)->has(Inventory::factory()->state([
                'quantity' => $quantity,
                'reorder_level' => 5,
            ]))->create([
                'product_code' => $code, 'name' => $name, 'description' => null, 'brand' => $brand,
                'price' => $price, 'is_active' => $active,
            ]);
        }
    }
}
