<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class ProductSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        \Illuminate\Support\Facades\DB::table('products')->insert([
            'name' => 'Flash Sale Item',
            'price' => 99.99,
            'stock' => 100,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
