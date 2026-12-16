TradeMaster for WebSpace Engine
====
####(Plugin)

The plugin implements the functionality of integration with the system of trade and warehouse accounting.

#### Установка
Place it in the `plugin` folder and include it in `installed.php` by adding the line:
```php
// tm plugin
$plugins->register(\Plugin\TradeMaster\TradeMasterPlugin::class);
```

#### API
`POST /api/tm/v1/reserve` — резерв / КП / заказ в TradeMaster без бизнес-логики корзины (без капчи, письма и редиректа).
Ключ API с правом записи `catalog/order` (или авторизованный пользователь). Параметры те же, что у `/cart/reserve`
(`products`, `delivery`, `phone`, `email`, `type`, ...). Ответ `201 {uuid, number}`; `400 {error}`; `502 {exception}`.
`/cart/reserve` работает поверх того же ядра (`ApiReserve::reserve`) и добавляет капчу, письмо клиенту и редирект.

`POST /api/tm/v1/mirror` — чтение из TradeMaster для сайта-зеркала (`platform-plugin-tm-mirror`):
`{endpoint, params}`, только разрешённый список методов и ключ с правом записи `catalog/order`.

#### События для других плагинов
Перед отправкой в TradeMaster отправляются только товары с `external_id`. Плагин, у которого есть
товары, неизвестные TM, может создать их и присвоить ID до отправки:

- `tm:order:before-send` — данные: `CatalogOrder`; после обработчиков товары заказа перечитываются
- `tm:cart:before-reserve` — данные: список uuid товаров корзины (резерв и КП, синхронно в запросе)

#### License
Licensed under the MIT license. See [License File](LICENSE.md) for more information.
