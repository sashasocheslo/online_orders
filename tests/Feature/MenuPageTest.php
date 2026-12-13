<?php

use App\Models\Menu;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\AiRecommendationFixture;

pest()->use(RefreshDatabase::class);

test('restaurant without a branded view opens with the default menu page', function () {
    ['menu' => $menu, 'products' => $products] = AiRecommendationFixture::restaurantMenu();

    $this->get(route('menu.show', $menu))
        ->assertOk()
        ->assertViewIs('menu.show')
        ->assertSee('FastFood Тест')
        ->assertSee($products['Класичний бургер']->name)
        ->assertSee('Бургери');

    $this->actingAs(User::factory()->create())
        ->get(route('menu.show', $menu))
        ->assertOk()
        ->assertSee('data-ai-assistant-toggle', false);
});

test('branded restaurants keep their own views', function (string $name, string $view) {
    $menu = Menu::query()->create(['name' => $name, 'image' => 'menus/test.png']);

    $this->get(route('menu.show', $menu))
        ->assertOk()
        ->assertViewIs($view);
})->with([
    "McDonald's" => ["McDonald's", 'menu_mac.show'],
    'KFC' => ['KFC', 'menu_kfc.show'],
    "Domino's Pizza" => ["Domino's Pizza", 'menu_pizza.show'],
]);

test('default menu page escapes the restaurant name', function () {
    $menu = Menu::query()->create([
        'name' => '<script>alert(1)</script> Ресторан',
        'image' => 'menus/test.png',
    ]);

    $this->get(route('menu.show', $menu))
        ->assertOk()
        ->assertDontSee('<script>alert(1)</script>', false);
});
