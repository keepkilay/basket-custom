# basket-custom
https://flomaster.flowers/personal/cart/
Кастомный компонент корзины и оформления заказа для проекта на 1С-Битрикс.

Компонент объединяет корзину, выбор доставки, выбор оплаты, ввод данных получателя и оформление заказа на одной странице. Используется как замена или расширение стандартного checkout-процесса Bitrix Sale.

## Назначение компонента

`365mg:basket_custom` отвечает за полный сценарий оформления заказа:

1. Загружает текущую корзину пользователя.
2. Показывает товары в корзине с количеством, ценами, скидками и изображениями.
3. Позволяет изменять количество товаров без перезагрузки страницы.
4. Позволяет удалять товары из корзины.
5. Пересчитывает итоговую сумму заказа.
6. Рассчитывает стоимость доставки.
7. Показывает доступные интервалы доставки.
8. Собирает данные покупателя и получателя.
9. Создает заказ в модуле `sale`.
10. Перенаправляет пользователя на оплату или страницу созданного заказа.

## Расчет доставки через карту Яндекс

При выборе точки доставки на карте Яндекс фронтенд получает координаты или адрес выбранной точки и отправляет данные в компонент через AJAX.

Пример логики на фронтенде:

```js
// Пользователь выбрал точку на карте Яндекс
function onDeliveryPointSelected(point) {
    const orderId = document.querySelector('input[name="ORDER_ID"]').value;

    BX.ajax.runComponentAction('365mg:basket_custom', 'calculateDelivery', {
        mode: 'ajax',
        data: {
            orderId: orderId,
            address: point.address,
            latitude: point.latitude,
            longitude: point.longitude
        }
    }).then(function (response) {
        const data = response.data;

        if (data.error) {
            console.log(data.message);
            return;
        }

        document.querySelector('[data-delivery-price]').textContent = data.deliveryPrice;
        document.querySelector('[data-order-total]').textContent = data.totalPrice;
    });
}

## Структура компонента

```text
local/components/365mg/basket_custom/
├── ajax.php
├── class.php
├── flomaster.json
└── templates/
    └── .default/
