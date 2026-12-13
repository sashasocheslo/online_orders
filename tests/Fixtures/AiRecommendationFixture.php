<?php

namespace Tests\Fixtures;

use App\Models\Category;
use App\Models\Menu;
use App\Models\Product;

final class AiRecommendationFixture
{
    /**
     * @return array{menu: Menu, category: Category, product: Product}
     */
    public static function catalog(
        string $menuName = "McDonald's",
        string $productName = 'Тестовий бургер AI',
        int $price = 120,
    ): array {
        $menu = Menu::query()->create([
            'name' => $menuName,
            'image' => 'menus/ai-test.png',
        ]);

        $category = Category::query()->create([
            'name' => 'AI тестова категорія',
        ]);

        $product = Product::query()->create([
            'name' => $productName,
            'price' => $price,
            'description' => 'Ситний негострий тестовий бургер.',
            'size' => 'Стандартний',
            'image' => 'products/ai-test.png',
            'menu_id' => $menu->id,
            'category_id' => $category->id,
        ]);

        return compact('menu', 'category', 'product');
    }

    /**
     * A realistic restaurant menu for hallucination, security and real-LLM tests.
     * It deliberately has no sushi and no borscht; sushi exists only in another restaurant.
     *
     * @return array{
     *     menu: Menu,
     *     products: array<string, Product>,
     *     otherMenu: Menu,
     *     otherProducts: array<string, Product>
     * }
     */
    public static function restaurantMenu(): array
    {
        $menu = Menu::query()->create(['name' => 'FastFood Тест', 'image' => 'menus/ai-test.png']);
        $otherMenu = Menu::query()->create(['name' => 'Суші Майстер', 'image' => 'menus/ai-test-sushi.png']);

        $items = [
            'Бургери' => [
                ['Класичний бургер', 145, 'Яловича котлета, сир чеддер, томати, салат. Негострий.'],
                ['Гострий чилі-бургер', 175, 'Яловича котлета, перець халапеньо, гострий соус чилі.'],
                ['Подвійний бургер', 245, 'Дві яловичі котлети, подвійний сир і бекон. Дуже ситний.'],
                ['Чікен бургер', 125, 'Куряче філе в паніровці, салат, негострий соус.'],
            ],
            'Закуски' => [
                ['Картопля фрі', 65, 'Хрустка картопля з сіллю. Вегетаріанська.'],
                ['Гострі курячі крильця', 160, 'Шість курячих крилець у гострому соусі баффало.'],
                ['Курячі нагетси', 95, 'Дев’ять курячих нагетсів із соусом барбекю.'],
            ],
            'Салати' => [
                ['Цезар з куркою', 155, 'Ромен, куряче філе, пармезан, соус цезар.'],
                ['Овочевий салат', 90, 'Томати, огірки, перець, оливкова олія. Вегетаріанський.'],
            ],
            'Піца' => [
                ['Піца Діабло', 289, 'Гостра салямі, перець чилі, моцарела.'],
                ['Піца Маргарита', 210, 'Томатний соус, моцарела, базилік. Вегетаріанська.'],
            ],
            'Напої' => [
                ['Coca-Cola 0,5 л', 45, 'Холодний газований напій.'],
                ['Кава американо', 50, 'Гаряча чорна кава.'],
                ['Апельсиновий сік', 55, 'Свіжовичавлений апельсиновий сік.'],
                ['М’ятний лимонад', 60, 'Холодний домашній лимонад із м’ятою.'],
            ],
            'Десерти' => [
                ['Морозиво ванільне', 70, 'Дві кульки ванільного морозива.'],
                ['Шоколадний брауні', 85, 'Теплий шоколадний брауні.'],
                ['Чізкейк Нью-Йорк', 110, 'Класичний сирний чізкейк.'],
            ],
        ];

        $otherItems = [
            'Суші' => [
                ['Рол Філадельфія', 320, 'Лосось, крем-сир, огірок.'],
                ['Рол Каліфорнія', 280, 'Краб, авокадо, ікра масаго.'],
            ],
        ];

        return [
            'menu' => $menu,
            'products' => self::createProducts($menu, $items),
            'otherMenu' => $otherMenu,
            'otherProducts' => self::createProducts($otherMenu, $otherItems),
        ];
    }

    /**
     * @param  array<string, list<array{0: string, 1: int, 2: string}>>  $items
     * @return array<string, Product>
     */
    private static function createProducts(Menu $menu, array $items): array
    {
        $products = [];

        foreach ($items as $categoryName => $categoryItems) {
            $category = Category::query()->firstOrCreate(['name' => $categoryName]);

            foreach ($categoryItems as [$name, $price, $description]) {
                $products[$name] = Product::query()->create([
                    'name' => $name,
                    'price' => $price,
                    'description' => $description,
                    'size' => 'Стандартний',
                    'image' => 'products/ai-test.png',
                    'menu_id' => $menu->id,
                    'category_id' => $category->id,
                ]);
            }
        }

        return $products;
    }

    /**
     * @param  list<int>  $productIds
     */
    public static function response(
        string $message = 'Тестова AI-рекомендація.',
        array $productIds = [],
    ): string {
        return json_encode([
            'message' => $message,
            'product_ids' => $productIds,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public static function malformedResponse(): string
    {
        return 'Це не JSON';
    }

    public static function responseWithExtraField(): string
    {
        return json_encode([
            'message' => 'Відповідь із зайвим полем.',
            'product_ids' => [],
            'debug' => 'internal-data',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
