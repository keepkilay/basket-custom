<?php
if(!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true) die();

use Bitrix\Sale;
use Bitrix\Main\Loader;
use Bitrix\Main\Page\Asset;
use Bitrix\Main\Config\Option;
use Bitrix\Sale\Internals\PersonTypeTable;
use Bitrix\Sale\Internals\OrderPropsTable;
use Bitrix\Main\Context;
use Bitrix\Sale\Order;
use Bitrix\Sale\Basket;
use Bitrix\Sale\Delivery;
use Bitrix\Sale\PaySystem;
use Bitrix\Currency\CurrencyManager;
use Bitrix\Iblock\ElementTable;
use Bitrix\Sale\Fuser;
use Bitrix\Sale\Discount;
use Bitrix\Sale\DiscountCouponsManager;
use Bitrix\Sale\Discount\Context\Fuser as DiscountFuser;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Engine\ActionFilter;

class C365mgBasketCustom extends CBitrixComponent implements Controllerable
{
    public $basket;

    /** ID свойства CHECK_ADDRESS (кеш в рамках одного запроса) */
    protected $checkAddressPropId = null;

    /**
     * Возвращает ID свойства заказа с CODE=CHECK_ADDRESS для PERSON_TYPE_ID=1
     * @return int|null
     */
    protected function getCheckAddressPropId(): ?int
    {
        if ($this->checkAddressPropId !== null) {
            return $this->checkAddressPropId;
        }

        $row = OrderPropsTable::getList([
            'filter' => [
                '=ACTIVE'         => 'Y',
                '=PERSON_TYPE_ID' => ORDER_PERSON_TYPE_ID,
                '=CODE'           => 'CHECK_ADDRESS',
            ],
            'select' => ['ID'],
            'limit'  => 1,
            'cache'  => ['ttl' => 36000],
        ])->fetch();

        $this->checkAddressPropId = $row ? (int)$row['ID'] : null;
        return $this->checkAddressPropId;
    }

    public function configureActions()
    {
        $this->getBasket();
        return [
            'updateProducts' => [
                'prefilters' => [
                    new ActionFilter\HttpMethod(['POST']),
                    new ActionFilter\Csrf()
                ],
            ],
            'deleteProducts' => [
                'prefilters' => [
                    new ActionFilter\HttpMethod(['POST']),
                    new ActionFilter\Csrf()
                ],
            ],
            'changePayments' => [
                'prefilters' => [
                    new ActionFilter\HttpMethod(['POST']),
                    new ActionFilter\Csrf()
                ],
            ],
            'priceDelivery' => [
                'prefilters' => [
                    new ActionFilter\HttpMethod(['POST']),
                    new ActionFilter\Csrf()
                ],
            ],
            'submitOrder' => [
                'prefilters' => [
                    new ActionFilter\HttpMethod(['POST']),
                    new ActionFilter\Csrf()
                ],
            ],
            'getTimeSlots' => [
                'prefilters' => [
                    new ActionFilter\HttpMethod(['POST']),
                    new ActionFilter\Csrf()
                ],
            ],
            'getBasket' => [],
        ];
    }

    public function getBasket(){
        Loader::includeModule('sale');

        // 1) Загружаем корзину и собираем SKU_ID
        $this->basket = Sale\Basket::loadItemsForFUser(
            Sale\Fuser::getId(),
            Context::getCurrent()->getSite()
        );
        $skuIds = [];
        foreach ($this->basket as $item) {
            $skuIds[] = $item->getProductId();
        }
        $skuIds = array_unique($skuIds);

        // 2) Маппим SKU → PARENT_ID
        $parentMap = [];
        foreach ($skuIds as $skuId) {
            $info = \CCatalogSku::GetProductInfo($skuId);
            $parentMap[$skuId] = is_array($info) && $info['ID']
                ? (int)$info['ID']
                : $skuId;
        }
        $parentIds = array_unique(array_values($parentMap));

        // 3) Берём OFFER-список по родителям
        $catalogIblockId = getIblockIdByCode(CATALOG_IBLOCK_CODE);
        $offersList = \CCatalogSKU::GetOffersList(
            $parentIds,
            $catalogIblockId,
            ['ACTIVE' => 'Y'],
            ['ID', 'PROPERTY_OLD_PRICE']
        );

        // 4) Собираем старые цены: offerId → oldPrice
        $oldPrices = [];
        foreach ($offersList as $parentId => $offers) {
            foreach ($offers as $offer) {
                $offerId = (int)$offer['ID'];
                $oldPrices[$offerId] = isset($offer['PROPERTY_OLD_PRICE_VALUE'])
                    ? (float)$offer['PROPERTY_OLD_PRICE_VALUE']
                    : 0;
            }
        }

        // 5) Считаем скидки
        $discountContext = new DiscountFuser($this->basket->getFUserId());
        $discounts = Discount::buildFromBasket($this->basket, $discountContext);
        $discounts->calculate();
        $applyData = $discounts->getApplyResult(true);

        // 6) Заполняем basketCustom, ключом — ID элемента корзины
        foreach ($this->basket as $item) {
            $skuId = $item->getProductId();
            $code  = $item->getBasketCode();

            // единичная цена со скидкой
            if (isset($applyData['PRICES']['BASKET'][$code])) {
                $discounted = $applyData['PRICES']['BASKET'][$code]['PRICE'];
            } else {
                $discounted = $item->getFinalPrice() / $item->getQuantity();
            }

            // старая цена — смотрим в $oldPrices по SKU; если нет, fallback на базовую
            $oldPrice = $oldPrices[$skuId] ?? $item->getBasePrice();

            $this->basketCustom[$item->getId()] = [
                'OLD_PRICE'      => $oldPrice,
                'PRICE'          => $item->getBasePrice(),
                'DISCOUNT_PRICE' => $discounted,
            ];
        }
    }

    protected function getCatalogProductIblockId(): ?int
    {
        if (defined('CATALOG_IBLOCK_CODE')) {
            if (is_numeric(CATALOG_IBLOCK_CODE)) {
                return (int)CATALOG_IBLOCK_CODE;
            }

            $rsIblock = \CIBlock::GetList([], ['CODE' => CATALOG_IBLOCK_CODE]);
            if ($arIblock = $rsIblock->Fetch()) {
                return (int)$arIblock['ID'];
            }
        }

        return null;
    }

    /** Нормализуем чекбокс NA_ZAKAZ в булево */
    protected function isNaZakazOn($raw): bool
    {
        if ($raw === null) { return false; }
        $v = trim((string)$raw);
        if ($v === '') { return false; }
        $vUpper = mb_strtoupper($v);
        if (in_array($vUpper, ['N','0'], true)) { return false; }
        return in_array($vUpper, ['Y','1','ДА','YES','TRUE'], true) || $v !== '';
    }

    /**
     * Максимальный COUNT_DAY среди товаров "на заказ".
     * Берём свойства и у родителя (ИБ товаров), и у офферов (ИБ SKU).
     */
    protected function getMaxCountDayFromBasket(): int
    {
        $offset = $this->getDeliveryDaysOffsetFromBasket();
        return (int)($offset['min'] ?? 0);
    }

    protected function getMinCountDayFromBasket(): int
    {
        $offset = $this->getDeliveryDaysOffsetFromBasket();
        return (int)($offset['min'] ?? 0);
    }

    protected function getDeliveryDaysOffsetFromBasket(): array
    {
        Loader::includeModule('catalog');
        Loader::includeModule('iblock');
        Loader::includeModule('sale');

        $basket = Sale\Basket::loadItemsForFUser(
            Sale\Fuser::getId(),
            Context::getCurrent()->getSite()
        );

        if (!$basket || $basket->isEmpty()) {
            return [
                'min' => 0,
            ];
        }

        $skuIds = [];
        foreach ($basket as $it) {
            $skuIds[] = (int)$it->getProductId();
        }

        $skuIds = array_values(array_unique(array_filter($skuIds)));

        if (!$skuIds) {
            return [
                'min' => 0,
            ];
        }

        $parentIds = [];
        foreach ($skuIds as $pid) {
            $info = \CCatalogSku::GetProductInfo($pid);
            $parentIds[] = ($info && !empty($info['ID'])) ? (int)$info['ID'] : $pid;
        }
        $parentIds = array_values(array_unique($parentIds));

        $productIblockId = $this->getCatalogProductIblockId();
        if (!$productIblockId) {
            return [
                'min' => 0,
            ];
        }

        $skuInfo = \CCatalogSKU::GetInfoByProductIBlock($productIblockId);
        $offerIblockId = $skuInfo['IBLOCK_ID'] ?? null;

        $days = [];

        // 1) Родители
        if ($parentIds) {
            $rs = \CIBlockElement::GetList(
                [],
                [
                    'IBLOCK_ID' => $productIblockId,
                    'ID'        => $parentIds,
                    'ACTIVE'    => 'Y',
                ],
                false,
                false,
                ['ID', 'PROPERTY_COUNT_DAY', 'PROPERTY_NA_ZAKAZ']
            );

            while ($row = $rs->Fetch()) {
                if ($this->isNaZakazOn($row['PROPERTY_NA_ZAKAZ_VALUE'])) {
                    $cnt = (int)$row['PROPERTY_COUNT_DAY_VALUE'];
                    if ($cnt > 0) {
                        $days[] = $cnt;
                    }
                }
            }
        }

        // 2) Офферы
        if ($offerIblockId && $skuIds) {
            $rs2 = \CIBlockElement::GetList(
                [],
                [
                    'IBLOCK_ID' => $offerIblockId,
                    'ID'        => $skuIds,
                    'ACTIVE'    => 'Y',
                ],
                false,
                false,
                ['ID', 'PROPERTY_COUNT_DAY', 'PROPERTY_NA_ZAKAZ']
            );

            while ($row = $rs2->Fetch()) {
                if ($this->isNaZakazOn($row['PROPERTY_NA_ZAKAZ_VALUE'])) {
                    $cnt = (int)$row['PROPERTY_COUNT_DAY_VALUE'];
                    if ($cnt > 0) {
                        $days[] = $cnt;
                    }
                }
            }
        }

        if (empty($days)) {
            return [
                'min' => 0,
            ];
        }

        return [
            // минимально доступная дата определяется самым долгим товаром
            'min' => max($days),
        ];
    }


    public function getProductsInfo($skuIds){
        Loader::includeModule('iblock');
        Loader::includeModule('catalog');
        $parentMap = [];
        foreach ($skuIds as $skuId) {
            $productInfo = \CCatalogSku::GetProductInfo($skuId);
            if (is_array($productInfo) && !empty($productInfo['ID'])) {
                $parentMap[$skuId] = (int)$productInfo['ID'];  // нашли родителя
            } else {
                $parentMap[$skuId] = (int)$skuId;  // fallback: сам товар
            }
        }

        $parentIds = array_unique(array_values($parentMap));

        $pictures = [];
        if (!empty($parentIds)) {
            $res = ElementTable::getList([
                'filter' => [
                    'ID' => $parentIds,
                    'ACTIVE' => 'Y'
                ],
                'select' => ['ID', 'PREVIEW_PICTURE', 'DETAIL_PICTURE'],
            ]);

            while ($item = $res->fetch()) {
                $image = '';

                if (!empty($item['PREVIEW_PICTURE'])) {
                    $image = \CFile::GetPath($item['PREVIEW_PICTURE']);
                } elseif (!empty($item['DETAIL_PICTURE'])) {
                    $image = \CFile::GetPath($item['DETAIL_PICTURE']);
                } else {
                    $image = '/local/templates/main/noimage.png';
                }

                $pictures[$item['ID']] = $image;
            }
        }

        $result = [];
        foreach ($parentMap as $skuId => $parentId) {
            $result[$skuId] = $pictures[$parentId] ?? '/local/templates/main/noimage.png';
        }
        return $result;
    }

    private function getHtmlTotalSum(){

        $basketPrice   = \CCurrencyLang::CurrencyFormat($this->arResult['ORDER']['BASKET_PRICE'],   'RUB');

        $deliveryValue = $this->arResult['ORDER']['DELIVERY_PRICE'];
        if ($deliveryValue == 0) {
            $deliveryText = 'Бесплатно';
        } else {
            $deliveryText = \CCurrencyLang::CurrencyFormat($deliveryValue, 'RUB');
        }

        $totalPrice    = \CCurrencyLang::CurrencyFormat($this->arResult['ORDER']['TOTAL_PRICE'],    'RUB');

        $res = "<div class=\"cart-total__sum-block\">
        <p class=\"cart-total__paragraph\">Сумма товаров: {$basketPrice}</p>
        <p class=\"cart-total__paragraph\">Доставка: {$deliveryText}</p>
        <h5 class=\"cart-total__sum\">Итого с доставкой:
            <span>{$totalPrice}</span>
        </h5>
    </div>";
        return $res;
    }
    private function getHtmlBasketItems(){

        if ($this->template === null) {
            $this->InitComponentTemplate();
        }
        $tpl  = $this->getTemplate();
        $path = $tpl->GetFolder();

        $html = '';
        foreach ($this->basket as $item) {
            $productsIds[] = $item->getField('PRODUCT_ID');
        }

        if(!empty($productsIds)){
            $productsImages = $this->getProductsInfo($productsIds);
        }

        foreach ($this->basket as $item) {

            $qty = $item->getField('QUANTITY');
            $priceInfo = $this->basketCustom[$item->getId()];
            // единичные цены
            $unitOldPrice        = $priceInfo['OLD_PRICE'];
            $unitDiscountedPrice = $priceInfo['DISCOUNT_PRICE'];

            $totalDiscounted = $unitDiscountedPrice * $qty;

            if ($unitOldPrice > 0) {
                // старая цена за штуку, без домножения:
                $priceHtml = '
        <h5 class="cart-product__price cart-product__price--old">'
                    . \CCurrencyLang::CurrencyFormat($unitOldPrice, 'RUB') .
                    '</h5>
        <h3 class="cart-product__price">'
                    . \CCurrencyLang::CurrencyFormat($totalDiscounted, 'RUB') .
                    '</h3>';
            } else {
                // без скидки — просто сумма
                $priceHtml = '
        <h3 class="cart-product__price">'
                    . \CCurrencyLang::CurrencyFormat($unitDiscountedPrice * $qty, 'RUB') .
                    '</h3>';
            }

            $html .= '<article class="cart-product" data-product>
  <div class="cart-product__wrapper">
    <a href="'.$item->getField('DETAIL_PAGE_URL').'" class="cart-product__link">
      <img src="'.$productsImages[$item->getField('PRODUCT_ID')].'" class="cart-product__image" width="108" height="108" alt=" '.$item->getField('NAME').'">
    </a>

    <div class="cart-product__info">
      <h4 class="cart-product__name">
        '.$item->getField('NAME').'
      </h4>

      <div class="cart-product__counter">
        <div class="counter">
          <button class="button button--counter counter__button" type="button" data-action-trigger data-body=\'{"productId": "'.$item->getField('ID').'", "action": "minus"}\'>
            -
          </button>
          <input type="number" class="input counter__input" name="product-count" value="'.(int)$item->getField('QUANTITY').'" readonly min="1" max="99">
          <button class="button button--counter counter__button" type="button" data-action-trigger data-body=\'{"productId": "'.$item->getField('ID').'", "action": "plus"}\'>
            +
          </button>
        </div>
      </div>

      <div class="cart-product__price-container">

       '.$priceHtml.'

      </div>
    </div>

    <button class="button button--flat cart-product__delete-btn" type="button" data-action-url="/bitrix/services/main/ajax.php?sessid='.bitrix_sessid().'&c=365mg:basket_custom&action=deleteProducts&mode=class" data-body=\'{"productId": "'.$item->getField('ID').'"}\' data-additional-action="removeProduct">
      <svg class="svg ">
        <use xlink:href="'.$path.'/assets/svg/sprite.svg#cross"></use>
      </svg>
    </button>

  </div>
</article>';
        }
        return $html;

    }

    public function deleteProductsAction($productId)
    {
        $status = 'error';
        if (CModule::IncludeModule("sale")) {
            CSaleBasket::Delete($productId);
            $status = 'success';
        }
        return [
            'status' => $status,
            'productId' => $productId
        ];
    }

    public function basketItemController($productId,$action){
        foreach ($this->basket as $item) {
            if ((int)$item->getId() === (int)$productId) {
                $basketItem = $item;
                break;
            }
        }
        if (!$basketItem)
        {
            return [
                'status'    => 'error',
                'message'   => 'Товар не найден в корзине',
                'productId' => $productId,
            ];
        }

        // Текущая количество
        $currentQty = $basketItem->getQuantity();

        // Рассчитываем новое количество
        switch ($action) {
            case 'plus':
                $newQty = $currentQty + 1;
                break;

            case 'minus':
                // Не даем уйти в ноль и отрицательные значения
                $newQty = max(1, $currentQty - 1);
                break;

            default:
                return [
                    'status'    => 'error',
                    'message'   => 'Неизвестное действие',
                    'productId' => $productId,
                ];
        }

        // Устанавливаем новое количество и сохраняем корзину
        $basketItem->setField('QUANTITY', $newQty);
        $saveResult = $this->basket->save();

        if (!$saveResult->isSuccess())
        {
            $errors = array_map(
                function(\Bitrix\Main\Error $error) { return $error->getMessage(); },
                $saveResult->getErrors()
            );

            return [
                'status'    => 'error',
                'message'   => 'Не удалось сохранить корзину: '. implode('; ', $errors),
                'productId' => $productId,
            ];
        }

        return [
            'status'      => 'success',
            'productId'   => $productId,
            'newQuantity' => $newQty,
        ];
    }

    public function promoApply($promocode){
        $this->createOrder();
    }
    public function changePaymentsAction($paymentId)
    {
        $this->createOrder();
    }

    public function priceDeliveryAction()
    {

        $this->createOrder();
        return [
            'deliveryPrice' => $this->arResult['ORDER']['DELIVERY_PRICE'],
            'totalSumBlock' => $this->getHtmlTotalSum(),
            'orderAllowed' => $this->orderAllowed(),
            'orderAllowedInfo' => $this->orderAllowedInfo(),
            'deliveryDaysOffset' => $this->getDeliveryDaysOffsetFromBasket(),
        ];
    }
    public function submitOrderAction()
    {

        $this->createOrder(true);

        if($this->orderId>0){
            return [
                'orderId'=>$this->orderId,
                'redirectUrl'=>"/personal/cart/?ORDER_ID=".$this->orderId,
            ];
        }

    }

    public function updateProductsAction($productId,$action,$promocode=false)
    {
        if($action=='applyPromocode'){
            $this->promoApply($promocode);
        }else{
            $this->basketItemController($productId,$action);
        }

        $this->createOrder();

        $res['html'] = $this->getHtmlBasketItems();
        $res['totalSumBlock'] = $this->getHtmlTotalSum();
        $res['orderAllowed'] = $this->orderAllowed();
        $res['orderAllowedInfo'] = $this->orderAllowedInfo();
        $res['deliveryDaysOffset'] = $this->getDeliveryDaysOffsetFromBasket();
        $res['promocodeError'] = false;
        $res['sumAvailableDay'] = $this->getMinCountDayFromBasket();  // Новая переменная с максимальным COUNT_DAY возможной доставки

        return $res;
    }

    public function orderAllowed(): bool
    {
        $min = (float)\COption::GetOptionString("main", "MIN_SUM_ORDER", "0");
        $basket = (float)($this->arResult['ORDER']['BASKET_PRICE'] ?? 0);

        return $basket >= $min;
    }

    public function orderAllowedInfo(): array
    {
        $min = (float)\COption::GetOptionString("main", "MIN_SUM_ORDER", "0");
        $basket = (float)($this->arResult['ORDER']['BASKET_PRICE'] ?? 0);

        return [
            'minSum'   => $min,
            'sumOrder' => $basket,
            'needMore' => max(0, $min - $basket),
        ];
    }

    /**
     * шаблоны путей по умолчанию
     * @var array
     */
    protected $defaultUrlTemplates404 = array();

    /**
     * переменные шаблонов путей
     * @var array
     */
    protected $componentVariables = array();

    /**
     * страница шаблона
     * @var string
     */
    protected $page = '';

    /**
     * определяет переменные шаблонов и шаблоны путей
     */
    protected function setSefDefaultParams()
    {
        $this->defaultUrlTemplates404 = array(
            'sections' => '',
            'section' => '#SECTION_ID#/'
        );
        $this->componentVariables = array('SECTION_ID');
    }

    /** Вернул метод — собирает список свойств заказа и группирует их как раньше */
    protected function getOrderProps()
    {

        Loader::includeModule("sale");

        // Получаем типы плательщиков
        $personTypes = PersonTypeTable::getList([
            'filter' => [
                'ACTIVE' => 'Y',
                'ID' => 1
            ],
            'order' => [
                'SORT' => 'ASC'
            ],

            'select' => [
                'ID'
            ],

            'cache' => [
                'ttl' => 36000,
            ],
        ]);

        while ($personType = $personTypes->fetch()) {

            // Получаем свойства для типа плательщика
            $orderProps = OrderPropsTable::getList([
                'filter' => [
                    'ACTIVE' => 'Y',
                    'PERSON_TYPE_ID' => $personType['ID'],
                    'USER_PROPS'     => 'Y'
                ],
                'order' => [
                    'SORT' => 'ASC'
                ],

                'select' => [
                    '*',
                ],

                'cache' => [
                    'ttl' => 36000,
                ],
            ])->fetchAll();

        }

        foreach ($orderProps as $key => $itemOrder){
            $this->arResult["ORDER_PROPS"][$itemOrder["PROPS_GROUP_ID"]][] = $itemOrder;
        }
    }

    /** @var Sale\BasketItem $basketItem */
    protected function getBasketItems()
    {
        $this->arResult["BASKET_ITEMS"] = [];

        // 1) Загружаем корзину
        $basket = Sale\Basket::loadItemsForFUser(
            Sale\Fuser::getId(),
            \Bitrix\Main\Context::getCurrent()->getSite()
        );

        // 2) Собираем список SKU_ID
        $skuIds = [];
        /** @var \Bitrix\Sale\BasketItem $item */
        foreach ($basket as $item) {
            $skuIds[] = $item->getProductId();
        }
        $skuIds = array_unique($skuIds);
        if (empty($skuIds)) {
            return;
        }

        // 3) Маппим SKU → PRODUCT_ID
        $parentMap = [];
        foreach ($skuIds as $skuId) {
            $info = \CCatalogSku::GetProductInfo($skuId);
            $parentMap[$skuId] = (is_array($info) && !empty($info['ID'])) ? (int)$info['ID'] : $skuId;
        }
        $productIds = array_unique(array_values($parentMap));

        // 4) Получаем у каждого родителя список офферов с полем PROPERTY_OLD_PRICE
        $catalogIblockId = getIblockIdByCode(CATALOG_IBLOCK_CODE);
        $offersList = \CCatalogSKU::GetOffersList(
            $productIds,
            $catalogIblockId,
            ['ACTIVE' => 'Y'],
            ['ID', 'PROPERTY_OLD_PRICE']
        );
        // Старая цена SKU_ID → OLD_PRICE_VALUE
        $oldPrices = [];
        foreach ($offersList as $parentId => $offers) {
            foreach ($offers as $offer) {
                $offerId = (int)$offer['ID'];
                $oldPrices[$offerId] = isset($offer['PROPERTY_OLD_PRICE_VALUE']) ? (float)$offer['PROPERTY_OLD_PRICE_VALUE'] : 0;
            }
        }

        // 5) Подгружаем картинки товаров-родителей
        $pictures = [];
        if (!empty($productIds)) {
            $res = \CIBlockElement::GetList(
                ['ID' => 'ASC'],
                [
                    'IBLOCK_ID' => $catalogIblockId,
                    'ID'        => $productIds,
                    'ACTIVE'    => 'Y'
                ],
                false,
                false,
                ['ID','PREVIEW_PICTURE','DETAIL_PICTURE']
            );
            while ($el = $res->GetNext()) {
                $pid = (int)$el['ID'];
                if (!empty($el['PREVIEW_PICTURE'])) {
                    $pictures[$pid] = \CFile::GetPath($el['PREVIEW_PICTURE']);
                } elseif (!empty($el['DETAIL_PICTURE'])) {
                    $pictures[$pid] = \CFile::GetPath($el['DETAIL_PICTURE']);
                } else {
                    $pictures[$pid] = '/local/templates/main/noimage.png';
                }
            }
        }

        // 6) Формируем итог
        foreach ($basket as $item) {
            $skuId  = $item->getProductId();
            $prodId = $parentMap[$skuId];
            $img    = $pictures[$prodId] ?? '/local/templates/main/noimage.png';

            $this->arResult['BASKET_ITEMS'][] = [
                'ID'          => $item->getId(),
                'SKU_ID'      => $skuId,
                'PRODUCT_ID'  => $prodId,
                'NAME'        => $item->getField('NAME'),
                'QUANTITY'    => $item->getQuantity(),
                'PRICE'       => $item->getPrice(),
                'OLD_PRICE'   => $oldPrices[$skuId] ?? $item->getBasePrice(),
                'SUM'         => $item->getFinalPrice(),
                'PICTURE'     => $img,
            ];
        }
    }

    protected function getPaymentsList()
    {
        $this->arResult["PAYMENTS_LIST"] = array();

        // Получаем все активные платёжные системы
        $paySystemResult = \Bitrix\Sale\PaySystem\Manager::getList(array(
            'filter' => array('ACTIVE' => 'Y')
        ));

        while ($paySystem = $paySystemResult->fetch())
        {
            $this->arResult["PAYMENTS_LIST"][] = array(
                'ID'           => $paySystem['ID'],
                'NAME'         => $paySystem['NAME'],
                'ACTIVE'       => $paySystem['ACTIVE'],
                'SORT'         => $paySystem['SORT'],
            );
        }
    }

    public function getTimeSlotsAction()
    {
        // 1) Ночная доставка (опция)
        $forbidNightValue     = COption::GetOptionString("main", "FORBID_NIGHT_DELIVERY", "N");
        $nightDeliveryAllowed = ($forbidNightValue === 'Y');

        // 2) Интервалы дня и параметры слотов
        $slotLengthMinutes = 180; // 3 часа
        $stepMinutes       = 10;  // шаг 10 минут
        $assemblyMinutes   = 60;  // время на сборку

        // 3) Часовой пояс пользователя
        if (isset($_POST['USER_TIMEZONE']) && preg_match('/^[A-Za-z_\/]+$/', $_POST['USER_TIMEZONE'])) {
            $userTzString = $_POST['USER_TIMEZONE'];
        } else {
            $userTzString = date_default_timezone_get();
        }
        try {
            $tz = new \DateTimeZone($userTzString);
        } catch (\Exception $e) {
            $tz = new \DateTimeZone(date_default_timezone_get());
        }

        // === Ограничение выбора даты по COUNT_DAY / NA_ZAKAZ ===
        $minDeliveryOffset = $this->getMinCountDayFromBasket(); // null если ограничений нет
        $limitDateObj = null;
        if ($minDeliveryOffset) {
            $nowTmp = (new \DateTime('now', $tz))->setTime(0,0,0);
            $limitDateObj = (clone $nowTmp)->modify('+' . $minDeliveryOffset . ' days');
        }
        // === /Ограничение ===

        // 4) Основная логика (ожидаем дату в ORDER_PROP_36)
        if (!empty($_POST["ORDER_PROP_36"])) {
            global $APPLICATION;
            $APPLICATION->RestartBuffer();

            $postedDateStr = $_POST["ORDER_PROP_36"];
            try {
                $selectedDate = new \DateTime($postedDateStr, $tz);
            } catch (\Exception $e) {
                die(json_encode([
                    "status"  => "error",
                    "message" => "Неверный формат даты"
                ]));
            }
            $selectedDate->setTime(0, 0, 0);

            // === Проверяем лимит через DateTime (включительно)
//            if ($limitDateObj && $selectedDate > $limitDateObj) {
//                die(json_encode([
//                    "status"  => "error",
//                    "message" => "Для некоторых товаров доставка возможна не позднее чем через {$maxCountDay} дн. от сегодняшней даты."
//                ]));
//            }

            if ($limitDateObj && $selectedDate < $limitDateObj) {
                die(json_encode([
                    "status"  => "error",
                    "message" => "Для товаров под заказ самая ранняя возможная дата доставки — "
                        . $limitDateObj->format('d.m.Y')
                        . " (не ранее чем через {$minDeliveryOffset} дней)."
                ]));
            }
            // === /Проверка лимита ===

            $now = new \DateTime('now', $tz);

            $parseInterval = function(\DateTime $date, string $interval) {
                list($startStr, $endStr) = explode('-', $interval);
                list($sh, $sm) = explode(':', $startStr);
                list($eh, $em) = explode(':', $endStr);

                $start = clone $date;
                $start->setTime((int)$sh, (int)$sm, 0);

                $end = clone $date;
                if ((int)$eh === 24 && (int)$em === 0) {
                    $end->modify('+1 day')->setTime(0, 0, 0);
                } else {
                    $end->setTime((int)$eh, (int)$em, 0);
                }
                return [$start, $end];
            };

            $workInterval   = '09:00-21:00';
            $nightInterval  = '00:00-06:00';
            $morningInt     = '06:00-09:00';
            $lateInterval   = '21:00-24:00';

            list($workStart,    $workEnd)    = $parseInterval($selectedDate, $workInterval);
            list($nightStart,   $nightEnd)   = $parseInterval($selectedDate, $nightInterval);
            list($morningStart, $morningEnd) = $parseInterval($selectedDate, $morningInt);
            list($lateStart,    $lateEnd)    = $parseInterval($selectedDate, $lateInterval);

            $dayEnd = clone $selectedDate; $dayEnd->modify('+1 day')->setTime(0,0,0);
            $dayLatestStart = clone $dayEnd; $dayLatestStart->sub(new \DateInterval('PT'.$slotLengthMinutes.'M'));

            $today = new \DateTime('now', $tz);
            $today->setTime(0, 0, 0);

            $ceilToStep = function(\DateTime $dt) use ($stepMinutes): \DateTime {
                $dt = clone $dt;
                $sec = (int)$dt->format('s');
                if ($sec !== 0) { $dt->modify('-'.$sec.' seconds'); }
                $m = (int)$dt->format('i');
                $mod = $m % $stepMinutes;
                if ($mod > 0) {
                    $dt->modify('+' . ($stepMinutes - $mod) . ' minutes');
                }
                return $dt;
            };

            $generateSlots = function(\DateTime $periodStart,
                                      \DateTime $periodEnd,
                                      \DateTime $minStart) use ($slotLengthMinutes, $stepMinutes, $ceilToStep, $dayEnd, $dayLatestStart): array
            {
                $slots = [];

                $start = ($minStart > $periodStart) ? clone $minStart : clone $periodStart;
                $start = $ceilToStep($start);

                $slotLen = new \DateInterval('PT' . $slotLengthMinutes . 'M');
                $step    = new \DateInterval('PT' . $stepMinutes . 'M');

                $latestStart = ($dayLatestStart < $periodEnd) ? clone $dayLatestStart : clone $periodEnd;

                while ($start <= $latestStart) {
                    $end = (clone $start)->add($slotLen);
                    if ($end > $dayEnd) { break; }
                    $slots[] = $start->format('H:i') . ' - ' . $end->format('H:i');
                    $start->add($step);
                }
                return $slots;
            };

            $slots = [];

            $earliest = (clone $now)->add(new \DateInterval('PT' . $assemblyMinutes . 'M'));
            $earliest = $ceilToStep($earliest);

            $periods = [];
            if ($nightDeliveryAllowed) { $periods[] = [$nightStart, $nightEnd]; }
            $periods[] = [$morningStart, $morningEnd];
            $periods[] = [$workStart,    $workEnd];
            $periods[] = [$lateStart,    $lateEnd];

            $isToday = ($selectedDate == $today);

            foreach ($periods as [$pStart, $pEnd]) {
                $minStart = $isToday ? ( ($earliest > $pStart) ? clone $earliest : clone $pStart )
                    : clone $pStart;

                $tmpLatestStart = ($dayLatestStart < $pEnd) ? $dayLatestStart : $pEnd;
                if ($minStart <= $tmpLatestStart) {
                    $slots = array_merge($slots, $generateSlots($pStart, $pEnd, $minStart));
                }
            }

            $slots = array_values(array_unique($slots));

            if (empty($slots)) {
                $html = '<select id="timeslot-empty" name="delivery-timeslot" class="select select--empty button button-select" size="1" data-select-365=\'{"placeholder": "Слотов на эту дату не осталось"}\' data-validation-input required></select>';
            } else {
                $html  = "<select id=\"timeslot-select\" name=\"ORDER_PROP_39\" class=\"select button button-select\" size=\"1\" data-select-365='{\"placeholder\": \"Выберите таймслот\"}' data-validation-input required data-action-url=\"/bitrix/services/main/ajax.php?sessid=".bitrix_sessid()."&c=365mg:basket_custom&action=priceDelivery&mode=class\" data-collect=\"delivery-map-form\" data-additional-collect=\"orderForm,selfValue\" data-additional-action=\"updateTotalSumBlock\">\n";
                foreach ($slots as $slotText) {
                    $escaped = htmlspecialchars($slotText);
                    $html .= "  <option value=\"{$escaped}\">{$escaped}</option>\n";
                }
                $html .= "</select>";
            }

            die(json_encode([
                "status" => "success",
                "data"   => [
                    "html"        => $html,
                    "maxCountDay" => $maxCountDay,
                    "limitDate"   => $limitDateObj ? $limitDateObj->format('Y-m-d') : null
                ]
            ]));
        }
    }

    protected function getPostData()
    {
        $request = Bitrix\Main\Context::getCurrent()->getRequest();
        $post = $request->getPostList();
        if($post['paymentId']){
            $this->paymentId = (int)$post['paymentId'];
        }
        if($post['promocode']){
            $this->promocode = $post['promocode'];
        }
        if($post['ORDER_DESCRIPTION']){
            $this->orderDescription = $post['ORDER_DESCRIPTION'];
        }
        if($post['routeLength']){
            $this->routeLength = (float)$post['routeLength'];
        }
        if($post['ORDER_PROP_39']){
            $this->timeSelected = $post['ORDER_PROP_39'];
        }

        $this->orderPostProps = [];
        foreach ($_POST as $key => $value) {
            if (strpos($key, 'ORDER_PROP_') === 0) {
                if($post[$key] != 'undefined' && !empty($post[$key])) {
                    $idProps = str_replace('ORDER_PROP_','',$key);
                    $this->orderPostProps[$idProps] = $post[$key];
                }
            }
        }

        if (isset($post['ORDER_PROP_39']) && $post['ORDER_PROP_39'] !== 'undefined' && $post['ORDER_PROP_39'] !== '') {
            $val = trim($post['ORDER_PROP_39']);
            $this->orderPostProps[39] = $val;
            $this->timeSelected = $val;
        } elseif (!isset($this->orderPostProps[39])
            && isset($post['delivery-timeslot']) && $post['delivery-timeslot'] !== 'undefined' && $post['delivery-timeslot'] !== '') {
            $val = trim($post['delivery-timeslot']);
            $this->orderPostProps[39] = $val;
            $this->timeSelected = $val;
        } else {
            if (isset($this->orderPostProps[39]) && $this->orderPostProps[39] !== '') {
                $this->timeSelected = $this->orderPostProps[39];
            }
        }

        // CHECK_ADDRESS из свитча "Уточнить адрес у получателя"
        $checkAddressValue = isset($post['call_to_get_address']) ? 'Y' : 'N';

        $checkPropId = $this->getCheckAddressPropId();
        if ($checkPropId) {
            $this->orderPostProps[$checkPropId] = $checkAddressValue;
        }

    }

    protected function applyDeliveryBasketRule(\Bitrix\Sale\Order $order): void
    {
        $threshold = (float)\COption::GetOptionString("main", "TOTAL_SUM", "0"); // порог
        $add = (float)\COption::GetOptionString("main", "SUM_DELIVERY", "0"); // надбавка

        if ($threshold <= 0 || $add <= 0) {
            return;
        }

        $basket = $order->getBasket();
        if (!$basket || $basket->isEmpty()) {
            return;
        }

        $basketSum = (float)$basket->getPrice();

        if ($basketSum < $threshold) {
            $this->priceMapsDeliveryValue += $add;
        }
    }

    protected function calcPriceDelivery($order)
    {
        $pricePerKm = (float)Option::get('main', 'TARIFF', 30);
        $turnNightDelivery = Option::get('main', 'FORBID_NIGHT_DELIVERY', false);
        $intervalNightDelivery = Option::get('main', 'INTERVAL_NIGHT_DELIVERY', false);
        $priceNightDelivery = Option::get('main', 'NIGHT_PRICE_DELIVERY', false);

        if ($pricePerKm <= 0 || $this->routeLength <= 0) {
            $this->priceMapsDeliveryValue = 0;
        }else{
            $this->priceMapsDeliveryValue = $this->routeLength * $pricePerKm;
        }

        // 3) Если включена логика ночной доставки
        if ($turnNightDelivery && !empty($this->timeSelected)) {
            if ($this->isWithinNightInterval($this->timeSelected, $intervalNightDelivery)) {
                $this->priceMapsDeliveryValue += $priceNightDelivery;
            }
        }

        // 4) Правило "доп. надбавка к доставке при малой сумме корзины"
        $this->applyDeliveryBasketRule($order);

        $this->orderDeliveryPriceFinal = $this->priceMapsDeliveryValue;

    }

    public function isWithinNightInterval(string $userRange, string $nightRange): bool
    {
        if (!preg_match('/^(\d{2}):(\d{2})\s*-\s*(\d{2}):(\d{2})$/', $userRange, $u)) {
            throw new InvalidArgumentException("Неверный формат userRange: $userRange");
        }
        list(, $uhStart, $umStart, $uhEnd, $umEnd) = $u;
        $userStart = intval($uhStart) * 60 + intval($umStart);
        $userEnd   = intval($uhEnd)   * 60 + intval($umEnd);

        if (!preg_match('/^(\d{2}):(\d{2})-(\d{2}):(\d{2})$/', $nightRange, $n)) {
            throw new InvalidArgumentException("Неверный формат nightRange: $nightRange");
        }
        list(, $nhStart, $nmStart, $nhEnd, $nmEnd) = $n;
        $nightStart = intval($nhStart) * 60 + intval($nmStart);
        $nightEnd   = intval($nhEnd)   * 60 + intval($nmEnd);

        if ($nightEnd <= $nightStart) {
            $nightEnd += 24 * 60;
            if ($userEnd <= $userStart) {
                $userEnd += 24 * 60;
            }
        }

        return ($userStart >= $nightStart) && ($userEnd <= $nightEnd);
    }

    protected function createOrder($save = false)
    {
        global $USER;

        Loader::includeModule("sale");
        Loader::includeModule("catalog");

        // Читаем входные данные
        $this->getPostData();

        if ($save) { // проверяем только при непосредственном создании заказа
            if (empty($this->orderPostProps[39])) {
                throw new \RuntimeException("Пожалуйста, выберите время доставки или обратитесь к администратору.");
            }
        }

        // --- ВАЛИДАЦИЯ ДАТЫ ДОСТАВКИ ПРОТИВ COUNT_DAY (включительно) ---
        $maxCountDayForSave = $this->getMinCountDayFromBasket();
        if ($maxCountDayForSave && !empty($this->orderPostProps[36])) { // 36 — свойство "Дата доставки"
            try {
                $tz = new \DateTimeZone(date_default_timezone_get());
                $today0 = (new \DateTime('now', $tz))->setTime(0,0,0);
                $limitForSave = (clone $today0)->modify('+' . $maxCountDayForSave . ' days');

                $chosen = new \DateTime($this->orderPostProps[36], $tz);
                $chosen->setTime(0,0,0);

//                if ($chosen > $limitForSave) {
//                    throw new \RuntimeException(
//                        "Дата доставки позже допустимой (максимум +{$maxCountDayForSave} дн. от сегодня)."
//                    );
//                }

                if ($chosen < $limitForSave) {
                    throw new \RuntimeException(
                        "Самая ранняя доступная дата доставки — через {$maxCountDayForSave} дней."
                    );
                }

            } catch (\Exception $e) {
                throw new \RuntimeException("Некорректная дата доставки: " . $e->getMessage());
            }
        }
        // --- /ВАЛИДАЦИЯ ---

        // Настройки заказа
        $siteId       = Context::getCurrent()->getSite();
        $currencyCode = CurrencyManager::getBaseCurrency();

        // 1) Создаем сам заказ
        $order = Order::create(
            $siteId,
            $USER->isAuthorized() ? $USER->GetID() : 1
        );

        $order->setPersonTypeId(1);
        $order->setField('CURRENCY', $currencyCode);

        // 2) Привязываем корзину к заказу
        $basket = Sale\Basket::loadItemsForFUser(
            Sale\Fuser::getId(),
            $siteId
        );
        $order->setBasket($basket);

        // 3) Применяем промокод, если есть
        if ($this->promocode) {
            DiscountCouponsManager::init(
                DiscountCouponsManager::MODE_ORDER,
                [
                    'userId'  => $order->getUserId(),
                    'orderId' => $order->getId(),
                ]
            );
            DiscountCouponsManager::clearApply();
            if (!DiscountCouponsManager::add($this->promocode)) {
                $errors = DiscountCouponsManager::getErrors();
                throw new \Exception('Не удалось добавить купон: ' . implode('; ', $errors));
            }
        }

        // 4) Отгрузка
        $shipmentCollection = $order->getShipmentCollection();
        $shipment = $shipmentCollection->createItem();

        $this->calcPriceDelivery($order);
        $deliveryServiceId = DELIVERY_TYPE;
        $deliveryService = \Bitrix\Sale\Delivery\Services\Manager::getObjectById($deliveryServiceId);

        $shipment->setFields([
            'DELIVERY_ID'           => $deliveryServiceId,
            'DELIVERY_NAME'         => $deliveryService->getName(),
            'CURRENCY'              => $currencyCode,
            'CUSTOM_PRICE_DELIVERY' => 'Y',
            'PRICE_DELIVERY'        => $this->orderDeliveryPriceFinal,
            'BASE_PRICE_DELIVERY'   => $this->orderDeliveryPriceFinal,
        ]);
        $shipment->setBasePriceDelivery($this->orderDeliveryPriceFinal, true);

        // 5) Оплата (если выбрана)
        if ($this->paymentId) {
            $psId = (int)$this->paymentId;
            $paymentCollection = $order->getPaymentCollection();
            $payment = $paymentCollection->createItem();
            $payment->setField('SUM', $order->getPrice());
            $payment->setField('CURRENCY', $order->getCurrency());

            $psRow = \Bitrix\Sale\PaySystem\Manager::getById($psId);
            if (!$psRow || $psRow['ACTIVE'] !== 'Y') {
                throw new \RuntimeException('Платёжная система #'.$psId.' неактивна или не найдена.');
            }
            $payment->setField('PAY_SYSTEM_ID', $psId);
            $payment->setField('PAY_SYSTEM_NAME', (string)$psRow['NAME']);
        }

        // 6) Свойства заказа
        if (!empty($this->orderPostProps)) {
            $propertyCollection = $order->getPropertyCollection();
            foreach ($this->orderPostProps as $propId => $propValue) {
                $propItem = $propertyCollection->getItemByOrderPropertyId($propId);
                if ($propItem) {
                    $propItem->setValue($propValue);
                }
            }
        }

        // 7) Описание
        if ($this->orderDescription) {
            $order->setField('USER_DESCRIPTION', $this->orderDescription);
        }

        // 8) Пересчёт
        $order->doFinalAction();

        // Теперь считаем доставку по актуальной корзине + применяем правило надбавки
        $this->calcPriceDelivery($order);

        // Обновляем shipment ценой доставки и фиксируем кастомную цену
        $shipment->setFields([
            'CUSTOM_PRICE_DELIVERY' => 'Y',
            'PRICE_DELIVERY'        => $this->orderDeliveryPriceFinal,
            'BASE_PRICE_DELIVERY'   => $this->orderDeliveryPriceFinal,
        ]);
        $shipment->setBasePriceDelivery($this->orderDeliveryPriceFinal, true);

        // Пересчёт итогов заказа с новой доставкой
        $order->doFinalAction();

        // Проверка минималки по товарам (без доставки) — только при сохранении
        if ($save) {
            $min = (float)\COption::GetOptionString("main", "MIN_SUM_ORDER", "0");
            $basketPrice = (float)$order->getBasket()->getPrice();

            if ($basketPrice < $min) {
                throw new \RuntimeException("Минимальная сумма заказа — {$min} ₽ (без доставки).");
            }
        }

        // 9) arResult
        $basketPrice = $order->getBasket()->getPrice();
        $totalPrice  = $basketPrice + $this->orderDeliveryPriceFinal;

        $this->arResult['ORDER'] = [
            'BASKET_PRICE'   => $basketPrice,
            'DELIVERY_PRICE' => $this->orderDeliveryPriceFinal,
            'TOTAL_PRICE'    => $totalPrice,
        ];

        // 10) Сохранение
        if ($save) {
            $result = $order->save();
            if ($result->isSuccess()) {
                $this->orderId = $order->getId();

                // очищаем корзину пользователя
                $fUserId = \Bitrix\Sale\Fuser::getId();
                $siteId  = \Bitrix\Main\Context::getCurrent()->getSite();

                $basket = \Bitrix\Sale\Basket::loadItemsForFUser($fUserId, $siteId);
                $basket->clearCollection();
                $basket->save();
            } else {
                $errors = $result->getErrorCollection()->toArray();
                throw new \Exception('Ошибка сохранения заказа: ' . implode('; ', $errors));
            }
        }
    }

    /**
     * получение результатов
     */
    protected function getResult()
    {

        $this->getBasketItems();
        if (empty($this->arResult['BASKET_ITEMS'])) {
            $this->arResult['EMPTY_BASKET'] = true;
            return;
        }

        $this->getPaymentsList();
        $this->getOrderProps();
        $this->createOrder();

        $this->arResult['MIN_SUM_ORDER'] = (float)\COption::GetOptionString('main', 'MIN_SUM_ORDER', '0');

        $this->arResult['ORDER_ALLOWED_INFO'] = $this->orderAllowedInfo();
    }

    /**
     * выполняет логику работы компонента
     */
    public function executeComponent()
    {
        try
        {
            $this->setSefDefaultParams();
            $this->getResult();

            $this->includeComponentTemplate();
        }
        catch (Exception $e)
        {
            ShowError($e->getMessage());
        }
    }
}
