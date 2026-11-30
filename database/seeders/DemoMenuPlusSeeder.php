<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Product;
use App\Models\TaxRate;
use App\Models\Unit;
use Database\Seeders\Concerns\SeedsDemoData;
use Illuminate\Database\Seeder;

/**
 * More of the menu: a second wave of dishes on top of DemoMenuSeeder's thirty,
 * so a shop that wants a full card (fifty and more dishes, sixty-six here)
 * has one. Run it after DemoMenuSeeder - it files the new dishes under the
 * categories that seeder created, and adds three more (Snacks & Chaat, Soups,
 * Chinese).
 *
 * Costs and prices keep the same 25-35% food cost as the first wave, so the
 * margin report still reads true. Safe to re-run: a dish whose name is already
 * on the menu is skipped.
 */
class DemoMenuPlusSeeder extends Seeder
{
    use SeedsDemoData;

    /** New top-level categories, in the order they appear after the first wave. */
    private const EXTRA_CATEGORIES = ['Snacks & Chaat', 'Soups', 'Chinese'];

    /**
     * name, category, food type, spice, GST, cost, price, prep mins, serves
     * A null food type is a bottled / packed line that sits on a shelf.
     */
    public const DISHES = [
        // Starters
        ['Paneer Chilli', 'Veg Starters', 'veg', 3, 5, 96, 290, 15, 2],
        ['Veg Spring Roll', 'Veg Starters', 'veg', 1, 5, 58, 190, 12, 2],
        ['Honey Chilli Potato', 'Veg Starters', 'veg', 2, 5, 52, 210, 12, 2],
        ['Dahi Ke Kebab', 'Veg Starters', 'veg', 0, 5, 74, 250, 15, 2],
        ['Tandoori Chicken', 'Non-veg Starters', 'non_veg', 2, 5, 172, 480, 28, 2],
        ['Chicken 65', 'Non-veg Starters', 'non_veg', 3, 5, 128, 360, 16, 2],
        ['Fish Finger', 'Non-veg Starters', 'non_veg', 1, 5, 148, 420, 14, 2],

        // Main course
        ['Shahi Paneer', 'Vegetarian', 'veg', 1, 5, 118, 340, 18, 2],
        ['Malai Kofta', 'Vegetarian', 'veg', 1, 5, 106, 320, 20, 2],
        ['Dal Tadka', 'Vegetarian', 'veg', 1, 5, 58, 220, 14, 2],
        ['Chole Masala', 'Vegetarian', 'veg', 2, 5, 62, 230, 16, 2],
        ['Palak Paneer', 'Vegetarian', 'veg', 1, 5, 104, 310, 18, 2],
        ['Mix Veg', 'Vegetarian', 'veg', 1, 5, 66, 240, 14, 2],
        ['Chicken Curry', 'Non-vegetarian', 'non_veg', 2, 5, 132, 380, 22, 2],
        ['Kadai Chicken', 'Non-vegetarian', 'non_veg', 3, 5, 146, 410, 22, 2],
        ['Egg Curry', 'Non-vegetarian', 'egg', 2, 5, 68, 250, 16, 2],
        ['Garlic Naan', 'Indian Breads', 'veg', 0, 5, 18, 75, 8, 1],
        ['Missi Roti', 'Indian Breads', 'veg', 0, 5, 12, 50, 7, 1],
        ['Veg Pulao', 'Rice & Biryani', 'veg', 1, 5, 54, 210, 18, 2],
        ['Steamed Rice', 'Rice & Biryani', 'veg', 0, 5, 28, 120, 12, 2],

        // Breakfast
        ['Idli Sambar', 'Breakfast', 'veg', 1, 5, 28, 120, 10, 1],
        ['Chole Bhature', 'Breakfast', 'veg', 2, 5, 52, 190, 14, 1],

        // Desserts
        ['Rasmalai', 'Desserts', 'veg', 0, 5, 34, 140, 5, 2],
        ['Kheer', 'Desserts', 'veg', 0, 5, 30, 120, 5, 1],
        ['Brownie with Ice Cream', 'Desserts', 'egg', 0, 5, 58, 190, 6, 1],

        // Beverages
        ['Cappuccino', 'Hot', 'veg', 0, 5, 24, 120, 6, 1],
        ['Mango Shake', 'Cold', 'veg', 0, 5, 38, 150, 5, 1],
        ['Masala Chaas', 'Cold', 'veg', 0, 5, 14, 60, 3, 1],
        ['Cold Coffee', 'Cold', 'veg', 0, 5, 36, 140, 5, 1],
        ['Soft Drink 300ml', 'Cold', null, 0, 18, 30, 50, 0, null],

        // Snacks & Chaat
        ['Samosa (2 pcs)', 'Snacks & Chaat', 'veg', 1, 5, 22, 70, 6, 1],
        ['Pav Bhaji', 'Snacks & Chaat', 'veg', 2, 5, 48, 180, 12, 1],
        ['Papdi Chaat', 'Snacks & Chaat', 'veg', 2, 5, 32, 120, 8, 1],
        ['Veg Burger', 'Snacks & Chaat', 'veg', 1, 5, 44, 160, 10, 1],
        ['French Fries', 'Snacks & Chaat', 'veg', 0, 5, 30, 130, 8, 1],
        ['Veg Sandwich', 'Snacks & Chaat', 'veg', 0, 5, 34, 130, 8, 1],

        // Soups
        ['Tomato Soup', 'Soups', 'veg', 0, 5, 24, 120, 8, 1],
        ['Hot & Sour Soup', 'Soups', 'veg', 2, 5, 28, 130, 8, 1],

        // Chinese
        ['Hakka Noodles', 'Chinese', 'veg', 1, 5, 54, 190, 12, 2],
        ['Veg Fried Rice', 'Chinese', 'veg', 1, 5, 52, 180, 12, 2],
        ['Veg Manchurian', 'Chinese', 'veg', 2, 5, 68, 210, 14, 2],
    ];

    public function run(): void
    {
        $this->seedRandom(11);

        $order = (int) (Category::query()->max('sort_order') ?? 0);
        $categories = Category::query()->pluck('id', 'name');

        foreach (self::EXTRA_CATEGORIES as $name) {
            if (! isset($categories[$name])) {
                $categories[$name] = Category::query()->create([
                    'name' => $name,
                    'slug' => Category::uniqueSlug($name),
                    'description' => $name.' on the menu.',
                    'is_active' => true,
                    'sort_order' => ++$order,
                ])->id;
            }
        }

        $rate = fn (int $percent) => TaxRate::query()->where('rate', $percent)->where('is_active', true)->first()?->id
            ?? TaxRate::query()->where('is_default', true)->value('id');

        $unit = Unit::query()->where('code', 'PCS')->value('id');
        $existing = Product::query()->pluck('name')->map(fn ($n) => mb_strtolower($n))->all();
        $base = (int) (Product::query()->max('sort_order') ?? 0);
        $added = 0;

        foreach (self::DISHES as $index => [$name, $category, $foodType, $spice, $gst, $cost, $price, $prep, $serves]) {
            if (in_array(mb_strtolower($name), $existing, true)) {
                continue;
            }

            $packed = $foodType === null;

            Product::query()->create([
                'name' => $name,
                'slug' => Product::uniqueSlug($name),
                'sku' => Product::generateSku($name),
                'barcode' => $packed ? '8901030'.str_pad((string) (700 + $index), 6, '0', STR_PAD_LEFT) : null,
                'category_id' => $categories[$category] ?? null,
                'unit_id' => $unit,
                'tax_rate_id' => $rate($gst),
                'hsn_code' => $packed ? '2202' : '996331',
                'purchase_price' => $cost,
                'mrp' => $price,
                'selling_price' => $price,
                'tax_inclusive' => true,
                'delivery_price' => $packed ? null : round($price * 1.15),
                'food_type' => $foodType,
                'spice_level' => $spice,
                'serves' => $serves,
                'prep_minutes' => $prep ?: null,
                'available_from' => $name === 'Idli Sambar' || $name === 'Chole Bhature' ? '07:00' : null,
                'available_to' => $name === 'Idli Sambar' || $name === 'Chole Bhature' ? '11:30' : null,
                'min_stock' => $packed ? 24 : 0,
                'reorder_level' => $packed ? 48 : 0,
                'track_batches' => $packed,
                'is_made_to_order' => ! $packed,
                'short_description' => $name.', made to order.',
                'is_active' => true,
                'is_published' => true,
                'is_featured' => in_array($name, ['Shahi Paneer', 'Chicken 65', 'Pav Bhaji', 'Rasmalai'], true),
                'sort_order' => $base + $index + 1,
            ]);

            $added++;
        }

        $this->say(sprintf('%d more dishes.', $added));
    }
}
