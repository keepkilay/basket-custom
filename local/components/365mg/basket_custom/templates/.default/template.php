<?php if (!defined("B_PROLOG_INCLUDED") || (B_PROLOG_INCLUDED !== true)) {
    die();
}

use Bitrix\Main\Localization\Loc;
use Bitrix\Sale\Order;
use Bitrix\Sale\PaySystem;

use \Bitrix\Main,
    Bitrix\Main\Loader,
    Bitrix\Main\Application,
    Bitrix\Currency,
    Bitrix\Sale\Delivery,
    Bitrix\Sale,
    Bitrix\Sale\Affiliate,
    Bitrix\Sale\DiscountCouponsManager,
    Bitrix\Main\Context;

/**
 * @var CMain $APPLICATION
 * @var CBitrixComponentTemplate $this
 * @var CBitrixPersonalOrderListComponent $component
 * @var array $arParams
 * @var array $arResult
 * @var string $templateFolder
 */
use Bitrix\Main\Page\Asset;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
    die();

Asset::getInstance()->addCss($this->GetFolder(). '/assets/css/bundle.css');
Asset::getInstance()->addJs($this->GetFolder() . "/assets/js/bundle.js");

?>

<?php
$orderId = (int)($_GET['ORDER_ID'] ?? 0);
if ($orderId > 0):
    $order = Order::load($orderId);
    if ($order):
        $dateInsert = $order->getDateInsert()->toString();
        $paymentCollection = $order->getPaymentCollection();
        $payment = $paymentCollection[0];
        $paySystem = $payment ? $payment->getPaySystem() : null;

        // ======== РЕДИРЕКТЫ КАК В РАБОЧЕМ ФАЙЛЕ (ДО ЛЮБОГО ВЫВОДА РАЗМЕТКИ) ========
        if ($paySystem)
        {
            CModule::IncludeModule("sale");
            $service = Sale\PaySystem\Manager::getObjectById($payment->getPaymentSystemId());
            $context = \Bitrix\Main\Application::getInstance()->getContext();
            $psId = (int)$payment->getPaymentSystemId();

            // ПС 25: редирект на внутренний обработчик /bms-group/
            if ($psId === 25) {
                $url = '/bms-group/?ORDER_ID='.$orderId;
                if (!headers_sent()) { LocalRedirect($url); exit; }
                else { echo '<script>location.replace('.json_encode($url).');</script>'; die(); }
            }

            // ПС 22: получаем HTML initiatePay, выдираем первую href и редиректим на BMS
            if ($psId === 22 && $service) {
                ob_start();
                $service->initiatePay($payment, $context->getRequest());
                $formPay = ob_get_clean();

                $formUrl = '';
                if (preg_match('#href="([^"]+)"#i', $formPay, $m)) {
                    $formUrl = $m[1];
                } elseif (preg_match("#href='([^']+)'#i", $formPay, $m)) {
                    $formUrl = $m[1];
                }
                if ($formUrl !== '') {
                    if (!headers_sent()) { header('Location: '.$formUrl); exit; }
                    else { echo '<script>location.replace('.json_encode($formUrl).');</script>'; die(); }
                }
            }

            // ПС 13: отрисуем форму и автосабмитим (как в рабочем файле)
            if ($psId === 13 && $service) {
                ?>
                <div style="display:none" class="bx_order_make">
                    <?php $service->initiatePay($payment, $context->getRequest()); ?>
                </div>
                <script>
                    document.addEventListener('DOMContentLoaded', function(){
                        var f = document.querySelector('.bx_order_make form');
                        if (f) f.submit();
                    });
                </script>
                <?php
            }
        }
        // ======== /РЕДИРЕКТЫ ========

        ?>
        <div class="bx_order_make">
            <b><?= Loc::getMessage("ORDER_MAKE_SUCCESS_TITLE", ["#ORDER_ID#" => $orderId]) ?: "Заказ сформирован" ?></b><br><br>

            <table class="sale_order_full_table">
                <tbody>
                <tr>
                    <td>
                        Ваш заказ <b>№<?= $orderId ?></b> от <?= $dateInsert ?> успешно создан.<br><br>
                        Вы можете следить за выполнением своего заказа в
                        <a href="/personal/">Персональном разделе сайта</a>.
                        Обратите внимание, что для входа в этот раздел вам необходимо будет ввести логин и пароль пользователя сайта.
                    </td>
                </tr>
                </tbody>
            </table>

            <br><br>

            <?php if ($paySystem): ?>
                <table class="sale_order_full_table">
                    <tbody>
                    <tr>
                        <td class="ps_logo">
                            <div class="pay_name">Оплата заказа</div>
                            <?php if ($paySystem->getField("LOGOTIP")): ?>
                                <?php
                                $logo = \CFile::GetFileArray($paySystem->getField("LOGOTIP"));
                                if ($logo):
                                    ?>
                                    <img src="<?= $logo["SRC"] ?>" alt="<?= htmlspecialcharsbx($paySystem->getField("NAME")) ?>" width="95" height="55">
                                <?php endif; ?>
                            <?php endif; ?>
                            <div class="paysystem_name"><?= htmlspecialcharsbx($paySystem->getField("NAME")) ?></div><br>
                        </td>
                    </tr>
                    <tr>
                        <td>
                            <!-- Здесь можно вывести кнопку "Оплатить" для онлайн-систем -->
                        </td>
                    </tr>
                    </tbody>
                </table>
            <?php

            // Для остальных ПС просто отрисуем initiatePay (если ещё не делали выше)
            if (isset($service) && $service instanceof \Bitrix\Sale\PaySystem\Service && !in_array((int)$payment->getPaymentSystemId(), [22,13,25], true)) {
                $service->initiatePay($payment, $context->getRequest());
            }

            // Доп. кейс: старый редирект Яндекс (ID=4)
            if($payment->getPaymentSystemId()==4){
            ?>
                <script>
                    var yandexBtn = document.querySelector('.sale-paysystem-yandex-button-item');
                    if (yandexBtn && yandexBtn.getAttribute('href')) {
                        location.href = yandexBtn.getAttribute('href');
                    }
                </script>
                <?php
            }

            endif; ?>
        </div>

        <?php return; ?>
    <?php endif; ?>
<?php endif; ?>


<?php
if (!empty($arResult['EMPTY_BASKET'])) { ?>
    <div class="cart-empty alert alert-warning">
        <p>Ваша корзина пуста.</p>
        <a href="<?= SITE_DIR ?>catalogue/" class="btn btn-primary">
            Перейти в каталог
        </a>
    </div>
    <? return; ?>
<?php }  ?>


<section class="cart">
    <div class="container">
        <h1 class="h2 cart__title"> Корзина </h1>

        <form
                class="grid grid--row-gap-32"
                data-validation-form
                data-action-url="/bitrix/services/main/ajax.php?sessid=<?= bitrix_sessid(); ?>&c=365mg:basket_custom&action=submitOrder&mode=class"
                data-collect="order-form"
                data-collect-id="order-form"
                data-additional-collect="deliveryRouteLength"
                id="order-form"
                data-delivery-controller
                novalidate

        >

            <input type="hidden" name="productId" value="0">

            <div class="grid__cell grid__cell--12-md cart__panel">
                <div
                        class="cart-products"
                        id="cart-products"
                        data-fake-form
                        data-additional-collect="deliveryRouteLength"
                        data-collect="order-form"
                        data-action-url="/bitrix/services/main/ajax.php?sessid=<? echo bitrix_sessid(); ?>&c=365mg:basket_custom&action=updateProducts&mode=class"
                        data-additional-action="updateTotalSumBlock"
                        data-replace-container-id="cart-products-container"
                        data-call-outside="cartProducts"
                        data-reinit-triggers
                >
                    <div id="cart-products-container">
                        <?php
                        /* Вывод товаров корзины осуществляется через AJAX-рендер, оставлено закомментированным */
                        ?>
                    </div>

                    <div class="promocode">

                        <div class="input-wrapper promocode__input-container">
                            <div class="input-container input-container--no-invalid">
                                <input
                                        type="text"
                                        class="input"
                                        name="promocode"
                                        placeholder="ВВЕДИТЕ ПРОМОКОД"
                                        id="promocode"
                                />
                            </div>

                            <p id="promocode-error" class="input-message input-message--invalid"></p>
                        </div>

                        <button
                                class="button button--green promocode__submit-btn"
                                type="button"
                                data-action-trigger
                                data-body='{"action": "applyPromocode"}'
                                data-additional-action="handlePromocodeResponse"
                        >
                            Применить
                        </button>

                    </div>
                </div>
            </div>

            <div class="grid__cell grid__cell--12-md cart__panel cart__panel--gray">

                <div class="cart-personal grid grid--row-gap-8">

                    <h4 class="grid__cell grid__cell--12 cart-personal__title">
                        Личные данные
                    </h4>

                    <?php
                    foreach ($arResult["ORDER_PROPS"][1] as $arContactInfo) {
                        if (empty($arContactInfo)) {
                            continue;
                        }

                        if ($arContactInfo["CODE"] !== "CHECKBOX_CUSTOMER_EQUAL_RECIPIENT") {
                            $code = $arContactInfo['CODE'];
                            $type = $code === 'EMAIL' ? 'email' : ($code === 'PHONE' ? 'tel' : 'text');
                            $required = ($code === 'FIO' || $code === 'PHONE') ? 'required' : '';
                            $maskAttr = $code === 'PHONE' ? 'data-inputmask="\'mask\': \'+ 7(999) 999-99-99\'" data-control-from="phone"' : ($code === 'FIO' ? 'data-control-from="fio"' : '');
                            ?>
                            <div class="grid__cell grid__cell--12-md">
                                <div class="input-wrapper">
                                    <div class="input-container">
                                        <input
                                                type="<?= $type ?>"
                                                class="input"
                                                placeholder="<?= htmlspecialchars($arContactInfo['NAME']) ?>"
                                                name="ORDER_PROP_<?= htmlspecialchars($arContactInfo['ID']) ?>"
                                                id="ORDER_PROP_<?= htmlspecialchars($arContactInfo['ID']) ?>"
                                                data-validation-input
                                            <?= $required ?>
                                            <?= $maskAttr ?>
                                        />
                                    </div>
                                </div>
                            </div>
                            <?php
                        } else {
                            ?>
                            <div class="grid__cell grid__cell--12-md">
                                <label class="checkbox-365 checkbox-365--full">
                                    <input
                                            class="checkbox-365__input"
                                            type="checkbox"
                                            name="ORDER_PROP_<?= htmlspecialchars($arContactInfo["ID"]) ?>"
                                            id="ORDER_PROP_<?= htmlspecialchars($arContactInfo["ID"]) ?>"
                                        <?= $arContactInfo["DEFAULT_VALUE"] === "Y" ? "checked" : "" ?>
                                            data-control-checkbox="fio, phone"
                                            value="Y"
                                            data-client-is-receiver
                                    />
                                    <div class="checkbox-365__wrap">
                                        <div class="checkbox-365__custom">
                                            <svg class="checkbox-365__icon">
                                                <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#done"></use>
                                            </svg>
                                        </div>
                                        <p class="checkbox-365__text">
                                            <?= htmlspecialchars($arContactInfo["NAME"]) ?>
                                        </p>
                                    </div>
                                </label>
                            </div>
                            <?php
                        }
                    }
                    ?>

                    <h4 class="grid__cell grid__cell--12 cart-personal__title">
                        Данные получателя
                    </h4>
                    <?php
                    foreach ($arResult["ORDER_PROPS"][8] as $arContactInfo) {
                        if (empty($arContactInfo)) {
                            continue;
                        } ?>
                        <div class="grid__cell grid__cell--12-md">
                            <div class="input-wrapper">
                                <div class="input-container">
                                    <input
                                            type="text"
                                            class="input "
                                            placeholder="<?= htmlspecialchars($arContactInfo["NAME"]) ?>"
                                            name="ORDER_PROP_<?= htmlspecialchars($arContactInfo["ID"]) ?>"
                                            id="ORDER_PROP_<?= htmlspecialchars($arContactInfo["ID"]) ?>"
                                            data-validation-input
                                            required
                                        <?php if ($arContactInfo["CODE"] === "PHONE_GET") { ?>
                                            data-inputmask="'mask': '+ 7(999) 999-99-99'"
                                            data-control-to="phone"
                                        <?php } elseif ($arContactInfo["CODE"] === "FIO_GET") { ?>
                                            data-control-from="fio"
                                            data-control-to="fio"
                                        <?php } ?>
                                    />
                                </div>
                            </div>
                        </div>
                    <?php } ?>

                </div>
            </div>

            <div class="grid__cell grid__cell--12-md cart__panel cart__panel--gray">
                <div class="cart-delivery grid grid--row-gap-16">
                    <h4 class="grid__cell grid__cell--12 cart-delivery__title">
                        Выберите адрес доставки
                    </h4>

                    <div class="grid__cell grid__cell--12">
                        <label
                                class="switcher-365 switcher-365--fit"
                                data-tippy="Доступен, если заказчик не является получатеелм"
                        >
                            <input
                                    class="switcher-365__input"
                                    type="checkbox"
                                    name="call_to_get_address"
                                    data-call-for-address
                            />
                            <div class="switcher-365__wrap">
                                <div class="switcher-365__custom-wrapper">
                                    <div class="switcher-365__custom"> </div>
                                </div>

                                <p class="switcher-365__text">Уточнить адрес у получателя</p>
                            </div>
                        </label>
                    </div>

                    <?php
                    foreach ($arResult["ORDER_PROPS"][2] as $key => $arContactInfo) {
                        if($arContactInfo["ID"] == "61"){
                            unset($arContactInfo);
                        }

                        if (!empty($arContactInfo)) {

                            if ($arContactInfo["CODE"] === "ADDR_CUSTOM") {
                                ?>
                                <div class="grid__cell grid__cell--12" data-delivery-input>
                                    <select
                                            id="select-suggests"
                                            name="ORDER_PROP_54"
                                            class="select button button-select"
                                            size="1"
                                            data-select-365='{"svgPath": "<?=$this->GetFolder()?>/assets/svg/sprite.svg", "placeholder": "Выберите адрес доставки", "search": { "suggests": true, "enabled": true, "placeholder": "Начните вводить адрес"}}'
                                            data-suggests-select
                                            data-validation-input
                                            required
                                    >
                                    </select>
                                </div>
                            <?php } else { ?>
                                <div class="grid__cell" data-delivery-input>
                                    <div class="input-wrapper">
                                        <div class="input-container">
                                            <input
                                                    type="<?= $arContactInfo["TYPE"]; ?>"
                                                    class="input "
                                                    placeholder="<?= $arContactInfo["NAME"]; ?>"
                                                    name="ORDER_PROP_<?= $arContactInfo["ID"]; ?>"
                                                    id="ORDER_PROP_<?= $arContactInfo["ID"]; ?>"
                                            />
                                        </div>
                                    </div>
                                </div>
                            <?php } ?>
                        <?php } ?>
                    <?php } ?>

                    <div class="grid__cell grid__cell--12">
                        <div class="input-wrapper ">
                            <label class="input-label input-label--last">Осталось <span data-max-length-status></span></label>

                            <div class="input-container">
                    <textarea
                            class="textarea-365 "
                            name="ORDER_DESCRIPTION"
                            id="ORDER_DESCRIPTION"
                            data-max-length="110"
                    ></textarea>
                            </div>

                            <label class="input-label">Дополнительный коментарий</label>
                        </div>
                    </div>

                </div>
            </div>

            <div class="grid__cell grid__cell--12-md cart__panel cart__panel--gray">
                <div class="cart-date grid grid--row-gap-16">
                    <h4 class="grid__cell grid__cell--12 cart-date__title">
                        Выберите дату доставки
                    </h4>
                    <?php
                    $deliveryOffset = $arResult['ORDER_ALLOWED_INFO']['deliveryDaysOffset'] ?? ['min' => null, 'max' => null];
                    $deliveryMinOffset = isset($deliveryOffset['min']) ? (int)$deliveryOffset['min'] : null;
                    $deliveryMaxOffset = isset($deliveryOffset['max']) ? (int)$deliveryOffset['max'] : null;

                    $deliveryMinDateText = '';
                    if ($deliveryMinOffset !== null && $deliveryMinOffset > 0) {
                        $deliveryMinDate = new \Bitrix\Main\Type\DateTime();
                        $deliveryMinDate->add('+' . $deliveryMinOffset . ' days');
                        $deliveryMinDateText = $deliveryMinDate->format('d.m');
                    }
                    ?>
                    <h5
                            class="grid__cell grid__cell--12 cart-date__subtitle"
                            data-min-delivery-title
                            data-delivery-offset-min="<?= htmlspecialcharsbx((string)$deliveryMinOffset) ?>"
                            data-delivery-offset-max="<?= htmlspecialcharsbx((string)$deliveryMaxOffset) ?>"
                    >
                        Доступно для доставки:
                        <span data-min-delivery-date><?= htmlspecialcharsbx($deliveryMinDateText ?: '—') ?></span>
                    </h5>

                    <?php
                    foreach ($arResult["ORDER_PROPS"][5] as $key => $arContactInfo) {
                        if (!empty($arContactInfo)) {
                            if($arContactInfo["ID"] == '39'){
                                continue;
                            }
                            ?>
                            <div class="grid__cell grid__cell--12">
                                <div class="input-wrapper">
                                    <div class="input-container">

                                        <input
                                                type="text"
                                                class="input input--noreadonly"
                                                placeholder="<?= $arContactInfo["NAME"]; ?>"
                                                name="ORDER_PROP_<?= $arContactInfo["ID"]; ?>"
                                                id="ORDER_PROP_<?= $arContactInfo["ID"]; ?>"
                                                readonly

                                                autocomplete="off" data-validation-input required data-datepicker
                                                data-action-url="/bitrix/services/main/ajax.php?sessid=<? echo bitrix_sessid(); ?>&c=365mg:basket_custom&action=getTimeSlots&mode=class"
                                                data-additional-collect="selfValue"
                                                data-replace-container-id="timeslots-container"
                                        />
                                    </div>
                                </div>
                            </div>
                            <div class="grid__cell grid__cell--12" id="timeslots-container">
                            </div>
                        <?php } ?>
                    <?php } ?>
                </div>
            </div>

            <div class="grid__cell grid__cell--12 cart__panel">
                <div class="cart-postcard">
                    <h4 class="cart-postcard__title">
                        Добавить открытку с вашими пожеланиями
                    </h4>
                    <div class="cart-postcard__field" data-disabled-control>
                        <?php
                        foreach ($arResult["ORDER_PROPS"][6] as $key => $arContactInfo) {

                            if (!empty($arContactInfo)) { ?>
                                <?php
                                if($arContactInfo["CODE"] === "CARD") {
                                    ?>
                                    <label class="checkbox-365 ">
                                        <input
                                                class="checkbox-365__input"
                                                type="checkbox"
                                                name="ORDER_PROP_<?=$arContactInfo['ID']?>"
                                                id="ORDER_PROP_<?=$arContactInfo['ID']?>"
                                                value="Y"
                                                data-disabled-checkbox
                                        />
                                        <div class="checkbox-365__wrap">
                                            <div class="checkbox-365__custom">
                                                <svg class="checkbox-365__icon">
                                                    <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#done"></use>
                                                </svg>
                                            </div>

                                            <p class="checkbox-365__text">
                                                Добавить открытку
                                            </p>

                                        </div>
                                    </label>
                                <?php } ?>
                                <?php
                                if($arContactInfo["CODE"] === "CARD_TEXT") {
                                    ?>
                                    <div class="input-wrapper input-wrapper--reversed">

                                        <div class="input-container">
                                    <textarea
                                            class="textarea-365 "
                                            name="ORDER_PROP_<?=$arContactInfo['ID']?>"
                                            id="ORDER_PROP_<?=$arContactInfo['ID']?>"
                                            placeholder="<?= $arContactInfo["DESCRIPTION"]; ?>"
                                            data-disabled-child
                                            data-max-length="110"
                                    ></textarea>
                                        </div>

                                        <label class="input-label">Осталось <span data-max-length-status></span></label>
                                    </div>
                                <?php } ?>
                            <?php } ?>
                        <?php } ?>
                    </div>
                </div>
            </div>

            <div class="grid__cell grid__cell--12 cart__panel">
                <div
                        class="cart-method"
                        data-fake-form
                        data-additional-collect="deliveryRouteLength"
                        data-collect="order-form"
                        data-action-url="/bitrix/services/main/ajax.php?sessid=<? echo bitrix_sessid(); ?>&c=365mg:basket_custom&action=changePayments&mode=class"
                        data-replace-container-id="cart-products-container"
                        data-additional-action="updateTotalSumBlock"
                        data-reinit-triggers
                >

                    <h4 class="cart-postcard__title">
                        Выберите метод оплаты
                    </h4>

                    <div class="cart-method__wrapper">
                        <?php
                        $i = 0;
                        foreach ($arResult["PAYMENTS_LIST"] as $paymentItem) {
                            $checked = ($i === 0) ? 'checked' : '';
                            ?>
                            <label class="radio-365" for="method_<?= $paymentItem['ID'] ?>">
                                <input
                                        class="radio-365__input"
                                        type="radio"
                                        name="paymentId"
                                        id="method_<?= $paymentItem['ID'] ?>"
                                        value="<?= $paymentItem['ID'] ?>"
                                    <?= $checked ?>
                                        data-validation-input
                                        required
                                        data-action-trigger
                                />
                                <div class="radio-365__wrap">
                                    <div class="radio-365__custom"></div>
                                    <p class="radio-365__text">
                                        <?= htmlspecialcharsBack($paymentItem['NAME']) ?>
                                    </p>
                                </div>
                            </label>
                            <?php $i++;?>
                        <?php } ?>
                    </div>
                </div>
            </div>

            <div class="grid__cell grid__cell--12 cart__panel">
                <div class="cart-total grid">
                    <h4 class="cart-total__title grid__cell grid__cell--12">
                        Итого
                    </h4>

                    <div class="cart-total__attention grid__cell--12">
                        <div
                                class="attention _blue _inner _fit _small"

                                data-closer
                        >
                            <div class="attention__wrapper">
                                <div class="attention__main">
                                    <div class="attention__icon-container">
                                        <svg class="svg attention__icon _blue" >
                                            <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#info"></use>
                                        </svg>
                                        <svg class="svg attention__icon _red" >
                                            <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#info"></use>
                                        </svg>
                                        <svg class="svg attention__icon _green" >
                                            <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#done-circle-2"></use>
                                        </svg>
                                        <svg class="svg attention__icon _yellow" >
                                            <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#warning-triangle-2"></use>
                                        </svg>
                                    </div>
                                    <div class="attention__textblock">


                                        <div class="attention__text">
                                            <p> Минимальная сумма заказа - <?= (int)$arResult['MIN_SUM_ORDER'] ?> ₽ </p>

                                        </div>

                                    </div>
                                </div>


                            </div>
                        </div>
                    </div>
                    <div class="cart-total__checkboxes grid__cell grid__cell--4 grid__cell--12-md">
                        <label class="checkbox-365 ">
                            <input
                                    class="checkbox-365__input"
                                    type="checkbox"
                                    name="ORDER_PROP_42"
                                    id="ORDER_PROP_42"
                                    value="Y"


                            />
                            <div class="checkbox-365__wrap">
                                <div class="checkbox-365__custom">
                                    <svg class="checkbox-365__icon">
                                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#done"></use>
                                    </svg>
                                </div>

                                <p class="checkbox-365__text">
                                    Я хочу получать информацию о скидках и акциах
                                </p>

                            </div>
                        </label>
                        <label class="checkbox-365 ">
                            <input
                                    class="checkbox-365__input"
                                    type="checkbox"
                                    name="ORDER_PROP_43"
                                    id="ORDER_PROP_43"
                                    value="Y"
                                    checked
                                    data-validation-input required
                            />
                            <div class="checkbox-365__wrap">
                                <div class="checkbox-365__custom">
                                    <svg class="checkbox-365__icon">
                                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#done"></use>
                                    </svg>
                                </div>

                                <p class="checkbox-365__text">
                                    Согласие на обработку персональных данных
                                </p>

                            </div>
                        </label>
                    </div>


                    <div class="cart-total__sum-wrapper grid__cell grid__cell--4 grid__cell--12-md" id="total-sum-block">
                    </div>

                    <div class="cart-total__submit-block grid__cell grid__cell--4 grid__cell--12-md">
                        <button
                                class="button button--green"
                                type="submit"
                                data-submit-btn
                        >
                            Оформить заказ
                        </button>
                    </div>
                </div>
            </div>

        </form>
    </div>
</section>


<div
        id="modal-delivery"
        class="modal-wrapper-365"
        data-modal
>
    <div class="modal-365">
        <div class="modal__wrapper-365">
            <div class="modal-365__header">
                <h3 class="modal-365__title">
                    Расчет стоимости доставки
                </h3>
            </div>

            <div class="modal-365__body">
                <div class="modal-365__content">
                    <form
                            class="delivery-map"
                            data-action-url="/bitrix/services/main/ajax.php?sessid=<? echo bitrix_sessid(); ?>&c=365mg:basket_custom&action=priceDelivery&mode=class"
                            data-additional-action="updateTotalSumBlock, updateDeliveryPrice"
                            data-replace-container-id="delivery-price-container"
                            data-collect="delivery-map-form"
                            data-additional-collect="orderForm"
                            data-collect-id="delivery-map-form"
                    >
                        <input
                                type="hidden"
                                class="input "

                                name="routeLength"
                                id="routeLength"

                                data-route-length data-action-trigger
                        />  <div
                                class="delivery-map__map"
                                data-delivery-map='{"basePlacemarkCoords": [55.76675, 37.60694]}'
                        >
                        </div>
                </div>
            </div>
        </div>

        <div class="modal-365__footer">
            <p class="modal-365__text" id="delivery-price-container"></p>

            <button
                    class="button button--green j_closeModal"
                    type="button"
            >
                Подтвердить
            </button>
        </div>

        <button class="button button-close modal-365__close j_closeModal" type="button">
            <svg class="svg " >
                <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#cross"></use>
            </svg>
        </button>
    </div>
</div>

<!-- ./ End of Modals -->
<div class="toast" data-toasts-controller>
</div>

<div class="toast__item" data-toast-template="warning">
    <div
            class="attention _yellow _toast"


    >
        <div class="attention__wrapper">
            <div class="attention__main">
                <div class="attention__icon-container">
                    <svg class="svg attention__icon _blue" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#info"></use>
                    </svg>
                    <svg class="svg attention__icon _red" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#info"></use>
                    </svg>
                    <svg class="svg attention__icon _green" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#done-circle-2"></use>
                    </svg>
                    <svg class="svg attention__icon _yellow" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#warning-triangle-2"></use>
                    </svg>
                </div>
                <div class="attention__textblock">

                    <div class="attention__text attention__text--title">
                        <p data-toast-title> Заголовок </p>
                    </div>

                    <div class="attention__text">
                        <p data-toast-text> Текст информационного уведомления </p>

                    </div>

                </div>
            </div>

            <div class="attention__controls">


                <button class="attention__button-action button button--secondary button--small button--radius-10" type="button">
                    Small solid button 32
                </button>


                <button
                        class="attention__button-close button button--flat"
                        type="button"
                        data-toast-close
                >
                    <svg class="svg " >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#cross"></use>
                    </svg>
                </button>
            </div>

        </div>
    </div>
</div>
<div class="toast__item" data-toast-template="error">
    <div
            class="attention _red _toast"


    >
        <div class="attention__wrapper">
            <div class="attention__main">
                <div class="attention__icon-container">
                    <svg class="svg attention__icon _blue" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#info"></use>
                    </svg>
                    <svg class="svg attention__icon _red" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#info"></use>
                    </svg>
                    <svg class="svg attention__icon _green" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#done-circle-2"></use>
                    </svg>
                    <svg class="svg attention__icon _yellow" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#warning-triangle-2"></use>
                    </svg>
                </div>
                <div class="attention__textblock">

                    <div class="attention__text attention__text--title">
                        <p data-toast-title> Заголовок </p>
                    </div>

                    <div class="attention__text">
                        <p data-toast-text> Текст информационного уведомления </p>

                    </div>

                </div>
            </div>

            <div class="attention__controls">


                <button class="attention__button-action button button--secondary button--small button--radius-10" type="button">
                    Small solid button 32
                </button>


                <button
                        class="attention__button-close button button--flat"
                        type="button"
                        data-toast-close
                >
                    <svg class="svg " >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#cross"></use>
                    </svg>
                </button>
            </div>

        </div>
    </div>
</div>
<div class="toast__item" data-toast-template="info">
    <div
            class="attention _blue _toast"


    >
        <div class="attention__wrapper">
            <div class="attention__main">
                <div class="attention__icon-container">
                    <svg class="svg attention__icon _blue" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#info"></use>
                    </svg>
                    <svg class="svg attention__icon _red" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#info"></use>
                    </svg>
                    <svg class="svg attention__icon _green" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#done-circle-2"></use>
                    </svg>
                    <svg class="svg attention__icon _yellow" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#warning-triangle-2"></use>
                    </svg>
                </div>
                <div class="attention__textblock">

                    <div class="attention__text attention__text--title">
                        <p data-toast-title> Заголовок </p>
                    </div>

                    <div class="attention__text">
                        <p data-toast-text> Текст информационного уведомления </p>

                    </div>

                </div>
            </div>

            <div class="attention__controls">


                <button class="attention__button-action button button--secondary button--small button--radius-10" type="button">
                    Small solid button 32
                </button>


                <button
                        class="attention__button-close button button--flat"
                        type="button"
                        data-toast-close
                >
                    <svg class="svg " >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#cross"></use>
                    </svg>
                </button>
            </div>

        </div>
    </div>
</div>
<div class="toast__item" data-toast-template="success">
    <div
            class="attention _green _toast"


    >
        <div class="attention__wrapper">
            <div class="attention__main">
                <div class="attention__icon-container">
                    <svg class="svg attention__icon _blue" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#info"></use>
                    </svg>
                    <svg class="svg attention__icon _red" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#info"></use>
                    </svg>
                    <svg class="svg attention__icon _green" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#done-circle-2"></use>
                    </svg>
                    <svg class="svg attention__icon _yellow" >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#warning-triangle-2"></use>
                    </svg>
                </div>
                <div class="attention__textblock">

                    <div class="attention__text attention__text--title">
                        <p data-toast-title> Заголовок </p>
                    </div>Минимальная сумма заказ

                    <div class="attention__text">
                        <p data-toast-text> Текст информационного уведомления </p>

                    </div>

                </div>
            </div>

            <div class="attention__controls">


                <button class="attention__button-action button button--secondary button--small button--radius-10" type="button">
                    Small solid button 32
                </button>


                <button
                        class="attention__button-close button button--flat"
                        type="button"
                        data-toast-close
                >
                    <svg class="svg " >
                        <use xlink:href="<?=$this->GetFolder()?>/assets/svg/sprite.svg#cross"></use>
                    </svg>
                </button>
            </div>

        </div>
    </div>
</div>


<div class="clear"></div>
<h2 style="margin-top: 20px;">К этому товару подходят</h2>

<div class="slider_2" style="margin-bottom: 0px;">
    <div class="row_sl">
        <div class="col2_sl_2">
            <div class="bxslider_card">
                <?php
                $arSelect = Array("ID", "NAME", "DATE_ACTIVE_FROM", "DETAIL_PAGE_URL", "DETAIL_PICTURE");
                $arFilter = Array("IBLOCK_ID"=>CATALOG_IBLOCK_CODE, "SECTION_ID"=>90, 'GLOBAL_ACTIVE'=>'Y');
                $res = CIBlockElement::GetList(Array(), $arFilter, false, false, $arSelect);
                while($ob = $res->GetNextElement())
                {
                    $arFields = $ob->GetFields();
                    ?>
                    <div>
                        <div class="pov_box" style="background-image: url( <?=CFile::GetPath($arFields['DETAIL_PICTURE']);?>);">
                            <div class="bot_pov">
                                <a href="<?=$arFields["DETAIL_PAGE_URL"];?>" target="_blank">
                                    <div class="title_pov"><?=$arFields["NAME"];?></div>
                                    <div class="text_pov"><?=$arFields["NAME"];?></div>
                                </a>
                            </div>
                        </div>
                    </div>
                <?php } ?>
            </div>
        </div>
        <div class="col3_sl_2">
            <div class="nav_sl_2">
                <ul class="ul_nav_sl_2">
                    <li class="btn_nav_left"></li>
                    <li class="btn_nav_right"></li>
                </ul>
                <div class="link_more_pov">
                    <a href="/catalogue/podarki/" class="link_more_povод" target="_blank">Смотреть
                        все <span class="arrow_pов_more"></span></a>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="clear"></div>


<script src="/bitrix/templates/main/js/jquery.bxslider.min.js"></script>
<script>
    $(document).ready(function () {
        $(".bxslider_card").bxSlider({
            mode: 'fade',
            autoHover: true,
            auto: true,
            pause: 4000,
            captions: true,
            pager: false,
            touchEnabled: false,
            nextSelector: "ul:not(.sl_20) .btn_nav_left",
            prevSelector: "ul:not(.sl_20) .btn_nav_right",
            minSlides: 1,
            maxSlides: 1,
            nextText: " ",
            prevText: " ",
            slideWidth: 1000,
            slideMargin: 8,
        });
    });
</script>