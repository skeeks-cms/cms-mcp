<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\models\CmsContentProperty;
use skeeks\cms\models\CmsSite;
use skeeks\cms\models\CmsTree;
use skeeks\cms\money\models\MoneyCurrency;
use skeeks\cms\rbac\CmsManager;
use skeeks\cms\shop\models\ShopDelivery;
use skeeks\cms\shop\models\ShopPaySystem;
use skeeks\cms\shop\models\ShopSite;
use skeeks\cms\shop\models\ShopStore;
use yii\base\UserException;
use yii\caching\TagDependency;
use yii\db\ActiveRecord;
use yii\db\Exception as DbException;
use yii\helpers\HtmlPurifier;
use yii\validators\EmailValidator;

/**
 * Настройки магазина, способы доставки и оплаты — тот же сайт, те же модели и то же право, что у разделов администрирования.
 *
 * Одно чтение и одно изменение: всё переданное сохраняется вместе или не сохраняется вовсе. Удаления нет, лишнее выключают.
 * Ключи и пароли служб не принимаются и не отдаются (ShopHandlerSettings). В текстах отказов нет ни одного переданного значения:
 * они попадают в журнал вызовов, а среди настроек есть адреса почты.
 */
class ShopSettingsService extends AbstractCmsService
{
    const MAX_ITEMS = 50;
    const MAX_MONEY = 999999999.99;

    /** Поле => [вид, название, что меняется на сайте, допустимые значения]. */
    const SETTINGS = [
        'is_show_cart' => ['bool', 'Корзина', 'false — корзины и кнопок «В корзину» на сайте нет, получается каталог без заказа.'],
        'is_show_prices' => ['bool', 'Показывать цены', 'false — цен не видно ни у одного товара. В заголовке и описании страницы для поисковиков цена остаётся.'],
        'is_show_prices_only_quantity' => ['bool', 'Цена только у товара в наличии', 'true — у товара без остатка цены не видно (если его нельзя и заказать: is_show_product_no_quantity).'],
        'is_show_product_no_price' => ['bool', 'Показывать товары без цены', 'false — товаров с нулевой или пустой ценой нет на главной, в подборках и в блоках. В самом разделе каталога стандартная тема их показывает всё равно.'],
        'is_show_button_no_price' => ['bool', 'Кнопка «В корзину» у товара без цены', 'true — товар без цены можно положить в корзину.'],
        'is_show_product_only_quantity' => ['choice', 'Какие товары показывать по наличию', 'Действует, пока посетитель не выбрал другое сам.', [0 => 'все товары', 1 => 'только в наличии', 2 => 'в наличии и под заказ']],
        'is_show_product_no_quantity' => ['bool', 'Кнопка «В корзину» у товара без остатка', 'true — товар, которого нет в наличии, можно заказать.'],
        'is_show_quantity_product' => ['bool', 'Показывать остаток', 'true — на странице товара видно, сколько штук осталось.'],
        'product_default_sort' => ['choice', 'Порядок товаров', 'Действует, пока посетитель не выбрал другой сам.', ['-popular' => 'сначала популярные', 'price' => 'сначала дешёвые', '-price' => 'сначала дорогие', '-new' => 'сначала новые', 'name' => 'по алфавиту']],
        'show_filter_property_ids' => ['properties', 'Какие фильтры показывать', 'Номера или коды характеристик. Пустой список — все фильтры, которые есть у товаров раздела.'],
        'open_filter_property_ids' => ['properties', 'Какие фильтры раскрыты сразу', 'Номера или коды характеристик. Остальные фильтры свёрнуты.'],
        'order_required_fields' => ['fields', 'Обязательные поля заказа', 'Без них покупатель не оформит заказ. Нужно хотя бы одно.', ['phone' => 'телефон', 'email' => 'почта', 'first_name' => 'имя', 'last_name' => 'фамилия']],
        'order_min_price' => ['money', 'Минимальная сумма заказа', '0 — любая сумма. Считается по товарам, без доставки.'],
        // Общей «бесплатной доставки от суммы» (order_free_shipping_from_price) здесь нет: магазин её не применяет и в администрировании не показывает, у доставки есть своя.
        'notify_emails' => ['emails', 'Кому писать о новых заказах', 'Адреса почты списком. Пустой список — писем о заказах сотрудникам нет.'],
        'catalog_cms_tree_id' => ['tree', 'Раздел каталога', 'Номер раздела этого сайта, внутри которого считаются разделы товаров. null — определяется сам.'],
    ];

    const PAY_FIELDS = ['id', 'name', 'description', 'is_active', 'priority', 'handler', 'handler_settings'];
    const DELIVERY_FIELDS = ['id', 'name', 'description', 'is_active', 'priority', 'handler', 'handler_settings', 'price', 'currency_code', 'free_price_from', 'pay_systems'];

    /** true, false или null — это не «да/нет». */
    public static function toBool($value): ?bool
    {
        foreach ([[true, 1, '1', 'true'], [false, 0, '0', 'false']] as $no => $same) {
            if (in_array($value, $same, true)) {
                return !$no;
            }
        }
        return null;
    }

    public function settingsGet(array $arguments): array
    {
        return $this->guarded(function () use ($arguments) {
            $site = $this->access($arguments, []);
            $shop = $this->shopSite((int)$site->id) ?: $this->newShopSite((int)$site->id);
            $settings = [];
            foreach (self::SETTINGS as $name => $about) {
                if (!$shop->hasAttribute($name)) {
                    continue;
                }
                $settings[$name] = ['title' => $about[1], 'value' => $this->settingData($shop, $name), 'about' => $about[2]] + (isset($about[3]) ? ['allowed' => (object)$about[3]] : []);
            }
            $properties = $this->propertyQuery((int)$site->id)->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC])->limit(51)->all();

            return [
                'cms_site_id' => (int)$site->id,
                'settings' => $settings,
                'filter_properties' => count($properties) > 50 ? 'Характеристик больше 50: найдите нужные в cms_content_property_list.' : array_map([$this, 'propertyBrief'], $properties),
                'pay_systems' => array_map([$this, 'payData'], $this->items(ShopPaySystem::class, (int)$site->id)),
                'deliveries' => array_map([$this, 'deliveryData'], $this->items(ShopDelivery::class, (int)$site->id)),
                'handlers' => [
                    'about' => 'handler — внешняя служба или особая форма на странице заказа. Способу без неё (handler: null) хватает названия и описания: оплата наличными, доставка по договорённости. keys вписывает только сотрудник в администрировании.',
                    'pay_systems' => $this->handlersData(\Yii::$app->shop->paysystemHandlers),
                    'deliveries' => $this->handlersData(\Yii::$app->shop->deliveryHandlers),
                ],
                'warnings' => $this->warnings($shop, (int)$site->id),
            ];
        });
    }

    public function settingsUpdate(array $arguments): array
    {
        return $this->guarded(function () use ($arguments) {
            $site = $this->access($arguments, ['settings', 'pay_systems', 'deliveries', 'dry_run']);
            $dry = self::toBool($arguments['dry_run'] ?? false);
            if ($dry === null) {
                throw new UserException('dry_run: нужно true или false. Ничего не изменено.');
            }
            $settings = $arguments['settings'] ?? [];
            if (!is_array($settings) || ($settings && array_keys($settings) === range(0, count($settings) - 1))) {
                throw new UserException('settings — объект {"имя настройки": значение}. Ничего не изменено.');
            }
            $pays = $this->rows($arguments, 'pay_systems');
            $deliveries = $this->rows($arguments, 'deliveries');
            if (!$settings && !$pays && !$deliveries) {
                throw new UserException('Нечего менять: передайте settings, pay_systems или deliveries. Что есть сейчас, показывает shop_settings_get.');
            }

            for ($try = 1; ; $try++) {
                try {
                    return $this->write($site, $settings, $pays, $deliveries, $dry);
                } catch (DbException $e) {
                    // Взаимная блокировка с соседним сохранением: база уже вернула всё назад, вызов повторяется целиком.
                    if ($try > 2 || (int)($e->errorInfo[1] ?? 0) !== 1213 || ShopSite::getDb()->transaction) {
                        throw $e;
                    }
                }
            }
        });
    }

    /** Всё или ничего. Проба идёт тем же путём и только в конце отказывается от записи. */
    protected function write($site, array $settings, array $pays, array $deliveries, bool $dry): array
    {
        $siteId = (int)$site->id;
        $transaction = ShopSite::getDb()->beginTransaction();
        try {
            // Одновременные вызовы идут по очереди: иначе повтор запроса создал бы второй такой же способ. Замок — на самом сайте:
            // строки настроек у нового сайта ещё нет, а два замка на пустом месте блокируют друг друга.
            ShopSite::getDb()->createCommand('SELECT id FROM '.CmsSite::tableName().' WHERE id=:id FOR UPDATE', [':id' => $siteId])->queryScalar();
            if (!$shop = $this->shopSite($siteId)) {
                $this->newShopSite($siteId)->save(false);
                $shop = $this->shopSite($siteId);
            }
            $result = ['saved' => !$dry, 'settings' => (object)$this->changeSettings($shop, $settings)];
            $made = [];
            foreach (['pay_systems' => $pays, 'deliveries' => $deliveries] as $list => $rows) {
                $result[$list] = [];
                foreach ($rows as $no => $row) {
                    [$model, $action] = $this->changeItem($list, $siteId, $row, $list.'['.$no.']');
                    $result[$list][] = ['action' => $action] + ($list === 'deliveries' ? $this->deliveryData($model) : $this->payData($model));
                    if ($action === 'created') {
                        $made[$list][(int)$model->id] = true;
                    }
                }
            }
            $result['warnings'] = $this->warnings($shop, $siteId);
            if ($dry) {
                $result = $this->withoutNumbers($result, $made);
                $result['message'] = 'Это проверка: ничего не сохранено. С теми же данными без dry_run всё сохранится.';
                $transaction->rollBack();
            } else {
                $transaction->commit();
            }
        } catch (\Throwable $e) {
            $transaction->isActive && $transaction->rollBack();
            throw $e;
        } finally {
            // После записи, а не только во время неё: другой запрос успел бы снова запомнить прежние настройки. После пробы — чтобы не осталось несохранённых.
            \Yii::$app->cache && TagDependency::invalidate(\Yii::$app->cache, [(new ShopSite())->getTableCacheTag(), (new ShopPaySystem())->getTableCacheTag(), (new ShopDelivery())->getTableCacheTag()]);
            foreach ([\Yii::$app->skeeks->site, \Yii::$app->cms->cmsSite] as $known) {
                if ($known && $known->isRelationPopulated('shopSite')) {
                    unset($known->shopSite);
                }
            }
        }

        return $result;
    }

    // Настройки сайта

    protected function changeSettings(ShopSite $shop, array $settings): array
    {
        if ($unknown = array_diff(array_keys($settings), array_keys(self::SETTINGS))) {
            throw new UserException('Нет такой настройки: '.implode(', ', array_map([ShopHandlerSettings::class, 'label'], $unknown)).'. Есть: '.implode(', ', array_keys(self::SETTINGS)).'. Ничего не изменено.');
        }
        $changes = [];
        foreach ($settings as $name => $value) {
            if (!$shop->hasAttribute($name)) {
                throw new UserException("Настройки {$name} нет у этой версии модуля «Магазин». Ничего не изменено.");
            }
            $from = $this->settingData($shop, $name);
            $shop->{$name} = $this->settingValue($shop, $name, $value);
            $changes[$name] = ['from' => $from];
        }
        if (!$changes) {
            return [];
        }
        // Только переданные: старая настройка, которая сегодня не прошла бы проверку, не мешает менять остальные.
        if (!$shop->validate(array_keys($changes))) {
            throw new UserException('settings: не подходит '.implode(', ', array_keys($shop->errors)).'. Ничего не изменено.');
        }
        $this->store($shop, array_keys($changes));
        foreach ($changes as $name => $change) {
            $changes[$name]['to'] = $this->settingData($shop, $name);
        }

        return $changes;
    }

    protected function settingValue(ShopSite $shop, string $name, $value)
    {
        $allowed = self::SETTINGS[$name][3] ?? [];
        $refuse = function (string $what) use ($name) {
            return new UserException('settings.'.$name.': '.$what.'. Ничего не изменено.');
        };
        switch (self::SETTINGS[$name][0]) {
            case 'bool':
                if (($bool = self::toBool($value)) === null) {
                    throw $refuse('нужно true или false');
                }
                return (int)$bool;
            case 'choice':
                if (!(is_int($value) || is_string($value)) || !isset($allowed[$value])) {
                    throw $refuse('допустимо '.$this->choices($allowed));
                }
                return $value;
            case 'money':
                return $this->money($value, 'settings.'.$name);
            case 'fields':
                $value = is_string($value) ? [$value] : $value;
                if (!is_array($value) || !$value || array_filter($value, static function ($one) use ($allowed) { return !is_string($one) || !isset($allowed[$one]); })) {
                    throw $refuse('нужен список, хотя бы одно из: '.$this->choices($allowed));
                }
                return array_values(array_unique($value));
            case 'emails':
                return $this->emails($value, $refuse);
            case 'properties':
                return $this->properties($value, (int)$shop->id, $refuse);
        }
        // Раздел каталога
        if ($value === null) {
            return null;
        }
        $tree = $this->number($value) ? CmsTree::findOne(['id' => $this->number($value), 'cms_site_id' => (int)$shop->id]) : null;
        if (!$tree) {
            throw $refuse('на этом сайте нет такого раздела. Номера разделов — cms_tree_list');
        }
        // Модель сверяет сайт с этим же разделом: без него проверка обрывается ошибкой.
        if (!$shop->catalogMainCmsTree) {
            throw $refuse('на сайте ещё нет ни одного раздела с типом каталога товаров. Сначала создайте его');
        }
        return (int)$tree->id;
    }

    protected function settingData(ShopSite $shop, string $name)
    {
        $value = $shop->{$name};
        switch (self::SETTINGS[$name][0]) {
            case 'bool':
                return (bool)$value;
            case 'choice':
                return is_int(array_keys(self::SETTINGS[$name][3])[0]) ? (int)$value : (string)$value;
            case 'money':
                return (float)$value;
            case 'emails':
                return array_values(array_filter($shop->notifyEmails, 'strlen'));
            case 'tree':
                return $value ? (int)$value : null;
        }
        // Только что созданная запись хранит список строкой.
        $list = array_values(array_filter(is_array($value) ? $value : explode(',', (string)$value), 'strlen'));
        if (self::SETTINGS[$name][0] === 'fields') {
            return $list;
        }
        $ids = array_map('intval', $list);
        $found = [];
        foreach ($ids ? $this->propertyQuery((int)$shop->id)->andWhere([CmsContentProperty::tableName().'.id' => $ids])->all() : [] as $property) {
            $found[(int)$property->id] = $this->propertyBrief($property);
        }
        return array_map(static function ($id) use ($found) { return $found[$id] ?? ['id' => $id, 'code' => null, 'name' => 'характеристики больше нет']; }, $ids);
    }

    protected function emails($value, callable $refuse): string
    {
        $value = $value === null ? [] : (is_string($value) ? preg_split('~[\s,;]+~', $value, -1, PREG_SPLIT_NO_EMPTY) : $value);
        if (!is_array($value) || count($value) > 50) {
            throw $refuse('нужен список адресов, не больше 50');
        }
        $validator = new EmailValidator();
        foreach (array_values($value) as $no => $email) {
            if (!is_string($email) || strpos($email, ',') !== false || !$validator->validate(trim($email))) {
                throw $refuse('адрес №'.($no + 1).' записан неверно');
            }
        }
        return implode(', ', array_unique(array_map('trim', $value)));
    }

    /** @return int[] */
    protected function properties($value, int $siteId, callable $refuse): array
    {
        $value = $value === null ? [] : $value;
        if (!is_array($value) || count($value) > 500) {
            throw $refuse('нужен список номеров или кодов характеристик');
        }
        $table = CmsContentProperty::tableName();
        $ids = [];
        foreach (array_values($value) as $no => $one) {
            $id = $this->number($one);
            if (!$id && (!is_string($one) || trim($one) === '')) {
                throw $refuse('№'.($no + 1).' в списке — не номер и не код характеристики');
            }
            $found = $this->propertyQuery($siteId)->andWhere($id ? [$table.'.id' => $id] : [$table.'.code' => trim($one)])->select($table.'.id')->column();
            if (!$found) {
                throw $refuse('характеристики №'.($no + 1).' из списка на этом сайте нет. Номера и коды — cms_content_property_list');
            }
            if (count($found) > 1) {
                throw $refuse('с кодом №'.($no + 1).' из списка несколько характеристик, передайте номер: '.implode(' или ', $found));
            }
            $ids[] = (int)$found[0];
        }
        return array_values(array_unique($ids));
    }

    /** Как в форме администрирования: характеристики этого сайта и общие. */
    protected function propertyQuery(int $siteId)
    {
        $table = CmsContentProperty::tableName();
        return CmsContentProperty::find()->andWhere(['or', [$table.'.cms_site_id' => $siteId], [$table.'.cms_site_id' => null]]);
    }

    protected function propertyBrief($property): array
    {
        return ['id' => (int)$property->id, 'code' => (string)$property->code, 'name' => (string)$property->name];
    }

    // Способы оплаты и доставки

    /** @return array [модель, created|updated|unchanged] */
    protected function changeItem(string $list, int $siteId, array $row, string $where): array
    {
        $isDelivery = $list === 'deliveries';
        $class = $isDelivery ? ShopDelivery::class : ShopPaySystem::class;
        $fields = $isDelivery ? self::DELIVERY_FIELDS : self::PAY_FIELDS;
        if ($unknown = array_diff(array_keys($row), $fields)) {
            foreach ($unknown as $name) {
                if (preg_match(ShopHandlerSettings::NEEDED, (string)$name) || in_array($name, ['component_config', 'config'], true)) {
                    throw new UserException("{$where}: ключи и пароли через API не принимаются (".ShopHandlerSettings::label($name).'). Их вписывает сотрудник в администрировании. Ничего не изменено.');
                }
            }
            throw new UserException("{$where}: нет поля ".implode(', ', array_map([ShopHandlerSettings::class, 'label'], $unknown)).'. Есть: '.implode(', ', $fields).'. Удаления нет: лишнее выключите, is_active: false. Ничего не изменено.');
        }
        $items = $this->items($class, $siteId);
        $model = $this->itemOf($class, $items, $row, $where);
        $isNew = $model->isNewRecord;
        $wasActive = !$isNew && (int)$model->is_active === 1;
        $names = $this->plainFields($model, $items, $row, $where, $isDelivery);

        $links = $isDelivery && array_key_exists('pay_systems', $row) ? $this->links($model, $siteId, $row['pay_systems'], $where) : null;
        [$handler, $handlerChanged] = $this->changeHandler($model, $isDelivery, $row, $where, $names);
        if ((int)$model->is_active === 1 && $handler && (!$wasActive || $handlerChanged)) {
            $this->assertReady($handler, $model, $where, $isNew);
        }

        if (!$model->validate($isNew ? null : $names)) {
            throw new UserException("{$where}: не подходит ".implode(', ', array_keys($model->errors)).'. Ничего не изменено.');
        }
        $changed = $isNew || $links !== null || array_filter($names, static function ($name) use ($model) {
            [$old, $new] = [$model->getOldAttribute($name), $model->{$name}];
            return $name === 'component_config' || (is_numeric($old) && is_numeric($new) ? (float)$old !== (float)$new : (string)$old !== (string)$new);
        });
        if ($changed) {
            if ($links !== null) {
                $model->shopPaySystems = $links;
            }
            $this->store($model, $names);
        }

        return [$class::findOne((int)$model->id), $isNew ? 'created' : ($changed ? 'updated' : 'unchanged')];
    }

    protected function itemOf(string $class, array $items, array $row, string $where): ActiveRecord
    {
        if (array_key_exists('id', $row) && $row['id'] !== null) {
            $id = $this->number($row['id']);
            foreach ($items as $item) {
                if ((int)$item->id === $id) {
                    return $item;
                }
            }
            throw new UserException("{$where}: на этом сайте нет способа с таким id. Номера — shop_settings_get. Ничего не изменено.");
        }
        if (!isset($row['name'])) {
            throw new UserException("{$where}: у нового способа нужно название (name), а чтобы изменить прежний — его id. Ничего не изменено.");
        }
        $model = new $class();
        $model->loadDefaultValues();
        $model->cms_site_id = (int)\Yii::$app->skeeks->site->id;
        $model->is_active = 1;
        $model->priority = $items ? max(array_map(static function ($item) { return (int)$item->priority; }, $items)) + 10 : 10;
        $model->component = null;
        return $model;
    }

    /** @return string[] какие поля модели заданы */
    protected function plainFields(ActiveRecord $model, array $items, array $row, string $where, bool $isDelivery): array
    {
        $names = [];
        $set = static function (string $name, $value) use ($model, &$names) {
            $model->{$name} = $value;
            $names[] = $name;
        };
        if (array_key_exists('name', $row)) {
            $name = is_string($row['name']) ? trim($row['name']) : '';
            if ($name === '' || mb_strlen($name) > 255 || strpbrk($name, '<>') !== false) {
                throw new UserException("{$where}.name: нужно название до 255 знаков, без тегов. Ничего не изменено.");
            }
            foreach ($items as $item) {
                if ($item !== $model && $this->same((string)$item->name, $name)) {
                    throw new UserException("{$where}: способ с таким названием уже есть, id={$item->id}. Чтобы изменить его, передайте id. Ничего не изменено.");
                }
            }
            $set('name', $name);
        }
        if (array_key_exists('description', $row)) {
            if ($row['description'] !== null && (!is_string($row['description']) || strlen($row['description']) > 20000)) {
                throw new UserException("{$where}.description: нужен текст до 20 000 байт. Ничего не изменено.");
            }
            // Страница заказа выводит описание как есть: оформление остаётся, скрипты и обработчики событий — нет.
            $set('description', trim(HtmlPurifier::process((string)$row['description'])));
        }
        if (array_key_exists('is_active', $row)) {
            if (($bool = self::toBool($row['is_active'])) === null) {
                throw new UserException("{$where}.is_active: нужно true или false. Ничего не изменено.");
            }
            $set('is_active', (int)$bool);
        }
        if (array_key_exists('priority', $row)) {
            $priority = $row['priority'];
            if (!is_int($priority) && !(is_string($priority) && ctype_digit($priority)) || $priority < 0 || $priority > 1000000) {
                throw new UserException("{$where}.priority: нужно целое число от 0 до 1000000, меньше — выше в списке. Ничего не изменено.");
            }
            $set('priority', (int)$priority);
        }
        if (!$isDelivery) {
            return $names;
        }
        foreach (['price', 'free_price_from'] as $name) {
            if (array_key_exists($name, $row)) {
                $set($name, $this->money($row[$name], $where.'.'.$name));
            }
        }
        if (array_key_exists('currency_code', $row)) {
            $codes = MoneyCurrency::find()->where(['is_active' => 1])->select('code')->column();
            if (!in_array($row['currency_code'], $codes, true)) {
                throw new UserException("{$where}.currency_code: допустимо ".implode(', ', $codes).'. Ничего не изменено.');
            }
            $set('currency_code', $row['currency_code']);
        }
        return $names;
    }

    /** @return array [ShopHandlerSettings|null, сменился ли обработчик] */
    protected function changeHandler(ActiveRecord $model, bool $isDelivery, array $row, string $where, array &$names): array
    {
        $catalog = $isDelivery ? \Yii::$app->shop->deliveryHandlers : \Yii::$app->shop->paysystemHandlers;
        $old = (string)$model->component;
        $new = array_key_exists('handler', $row) ? $row['handler'] : $old;
        $new = $new === null ? '' : $new;
        if (!is_string($new) || ($new !== $old && $new !== '' && !isset($catalog[$new]))) {
            throw new UserException("{$where}.handler: допустимо ".implode(', ', array_merge(array_keys($catalog), ['null'])).'. Ничего не изменено.');
        }
        $changed = $new !== $old;
        if ($changed && $old !== '' && $this->handler($model)->hasFilledKeys()) {
            throw new UserException("{$where}: у способа уже вписаны ключи, со сменой обработчика они пропали бы. Создайте новый способ, а этот выключите. Ничего не изменено.");
        }
        if ($changed) {
            $model->component = $new === '' ? null : $new;
            $model->component_config = [];
            array_push($names, 'component', 'component_config');
        }
        $handler = $new === '' ? null : $this->handler($model);
        $settings = $row['handler_settings'] ?? [];
        if (!is_array($settings)) {
            throw new UserException("{$where}.handler_settings: нужен объект {\"имя\": значение}. Ничего не изменено.");
        }
        if ($settings) {
            if (!$handler || !$handler->isInstalled()) {
                throw new UserException("{$where}: handler_settings бывают только у способа с установленным обработчиком. Ничего не изменено.");
            }
            $change = $handler->change($settings, $this->place($model));
            // Сохранённое остаётся как есть, вместе с ключами: дописываются только переданные настройки.
            $config = is_array($model->component_config) ? $model->component_config : [];
            if (array_diff_assoc(array_map('serialize', $change), array_map('serialize', array_intersect_key($config, $change)))) {
                $model->component_config = array_merge($config, $change);
                $names[] = 'component_config';
            }
        }
        $names = array_values(array_unique($names));
        return [$handler, $changed];
    }

    protected function assertReady(ShopHandlerSettings $handler, ActiveRecord $model, string $where, bool $isNew): void
    {
        if (!$handler->isInstalled()) {
            throw new UserException("{$where}: обработчик этого способа на сайте не установлен, включить его нельзя. Ничего не изменено.");
        }
        if ($missing = $handler->missing()) {
            throw new UserException("{$where}: способ нельзя включить, у обработчика «{$handler->name}» не заполнено: ".implode(', ', $missing).'. '
                .($isNew ? 'Создайте способ выключенным (is_active: false), затем сотрудник впишет ключи в администрировании — ' : 'Ключи вписывает сотрудник в администрировании — ')
                .$this->place($model).'. После этого включите. Ничего не изменено.');
        }
    }

    /**
     * Какие способы оплаты предложить с этой доставкой. Пустой список — все.
     *
     * @return ShopPaySystem[]|null null — ничего не меняется
     */
    protected function links(ShopDelivery $delivery, int $siteId, $value, string $where): ?array
    {
        if (!is_array($value)) {
            throw new UserException("{$where}.pay_systems: нужен список id или названий способов оплаты; пустой — подходят все. Ничего не изменено.");
        }
        $old = $delivery->isNewRecord ? [] : $delivery->getShopPaySystems()->select('id')->column();
        $old = array_map('intval', $old);
        $links = [];
        foreach (array_values($value) as $no => $one) {
            $id = $this->number($one);
            $found = array_values(array_filter($this->items(ShopPaySystem::class, $siteId), function ($pay) use ($id, $one) {
                return $id ? (int)$pay->id === $id : (is_string($one) && $this->same((string)$pay->name, $one));
            }));
            if (count($found) !== 1) {
                throw new UserException("{$where}.pay_systems: ".($found ? 'с названием №'.($no + 1).' из списка несколько способов оплаты, передайте id' : 'способа оплаты №'.($no + 1).' из списка на этом сайте нет. Новый передайте в pay_systems этого же вызова').'. Ничего не изменено.');
            }
            $pay = $found[0];
            // Форма администрирования выключенных не предлагает и при сохранении такую связь убрала бы.
            if ((int)$pay->is_active !== 1 && !in_array((int)$pay->id, $old, true)) {
                throw new UserException("{$where}.pay_systems: способ оплаты id={$pay->id} выключен. Сначала включите его. Ничего не изменено.");
            }
            $links[(int)$pay->id] = $pay;
        }
        $new = array_keys($links);
        sort($new);
        sort($old);
        return $new === $old ? null : array_values($links);
    }

    public function payData(ShopPaySystem $model): array
    {
        return $this->itemData($model);
    }

    public function deliveryData(ShopDelivery $model): array
    {
        $links = $model->getShopPaySystems()->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC])->all();
        $data = $this->itemData($model) + [
            'price' => (float)$model->price,
            'currency_code' => (string)$model->currency_code,
            'free_price_from' => (float)$model->free_price_from,
            'pay_systems' => array_map(static function ($pay) { return ['id' => (int)$pay->id, 'name' => (string)$pay->name, 'is_active' => (int)$pay->is_active === 1]; }, $links),
            'pay_systems_about' => $links ? 'только эти' : 'все включённые',
        ];
        // В администрировании этих границ не видно, а на странице заказа они действуют.
        foreach (['order_price_from', 'order_price_to'] as $name) {
            if ((float)$model->{$name}) {
                $data[$name] = (float)$model->{$name};
            }
        }
        return $data;
    }

    protected function itemData(ActiveRecord $model): array
    {
        $data = [
            'id' => (int)$model->id,
            'name' => (string)$model->name,
            'is_active' => (int)$model->is_active === 1,
            'priority' => (int)$model->priority,
            'description' => (string)$model->description,
            'handler' => $model->component ?: null,
        ];
        if ($model->component) {
            $handler = $this->handler($model);
            $data['handler_name'] = $handler->name;
            $data['handler_settings'] = (object)$handler->values();
            $data['keys'] = (object)$handler->keys();
            $data['ready'] = $handler->isInstalled() && !$handler->missing();
            if (!$handler->isInstalled()) {
                $data['problem'] = 'Обработчик на сайте не установлен.';
            } elseif ($missing = $handler->missing()) {
                $data['problem'] = 'Не заполнено: '.implode(', ', $missing).'.';
            }
        }
        return $data + ['admin_url' => $this->adminUrl($model)];
    }

    protected function handlersData(array $catalog): array
    {
        $result = [];
        foreach (array_keys($catalog) as $id) {
            $handler = new ShopHandlerSettings($catalog, (string)$id);
            if ($handler->isInstalled()) {
                $result[] = ['id' => (string)$id, 'name' => $handler->name, 'handler_settings' => (object)$handler->describe(), 'keys' => array_column($handler->keys(), 'title')];
            }
        }
        return $result;
    }

    protected function handler(ActiveRecord $model): ShopHandlerSettings
    {
        $isDelivery = $model instanceof ShopDelivery;
        return new ShopHandlerSettings($isDelivery ? \Yii::$app->shop->deliveryHandlers : \Yii::$app->shop->paysystemHandlers, (string)$model->component, $model->component_config, $isDelivery ? $model : null);
    }

    // Подсказки

    /** Что помешает покупателю оформить заказ. */
    protected function warnings(ShopSite $shop, int $siteId): array
    {
        $on = static function ($item) { return (int)$item->is_active === 1; };
        $pays = array_filter($this->items(ShopPaySystem::class, $siteId), $on);
        $deliveries = array_filter($this->items(ShopDelivery::class, $siteId), $on);
        $result = [];
        if (!$shop->is_show_cart) {
            return ['Корзина выключена (is_show_cart): заказать на сайте нельзя.'];
        }
        if (!\Yii::$app->skeeks->site->getShopTypePrices()->andWhere(['is_default' => 1])->exists()) {
            $result[] = 'Нет основного типа цены, товары останутся без цен: shop_type_price_create с is_default=true.';
        }
        if (!$pays) {
            $result[] = 'Нет ни одного включённого способа оплаты: заказ не оформить.';
        }
        if (!$deliveries) {
            $result[] = 'Нет ни одного включённого способа доставки: заказ не оформить.';
        }
        foreach ($deliveries as $delivery) {
            if ($delivery->component === 'pickup' && !ShopStore::find()->cmsSite()->active()->isSupplier(false)->andWhere(['>', 'address', ''])->exists()) {
                $result[] = "Доставка id={$delivery->id}: забирать неоткуда, на сайте нет действующего склада или магазина с адресом: shop_store_create или, если склад уже есть, address в shop_store_update.";
            }
            $links = $delivery->getShopPaySystems()->all();
            if ($links && !array_filter($links, $on)) {
                $result[] = "Доставка id={$delivery->id}: все способы оплаты, связанные с ней, выключены.";
            }
        }
        foreach (array_merge($pays, $deliveries) as $item) {
            if ($item->component && (!($handler = $this->handler($item))->isInstalled() || $handler->missing())) {
                $result[] = ($item instanceof ShopDelivery ? 'Доставка' : 'Оплата')." id={$item->id} включена, но её обработчик не настроен.";
            }
        }
        if (!array_filter($shop->notifyEmails, 'strlen')) {
            $result[] = 'Писем о новых заказах сотрудники не получают: notify_emails пуст.';
        }
        return $result;
    }

    protected function place(ActiveRecord $model): string
    {
        return $model instanceof ShopDelivery ? 'Магазин, способы доставки' : 'Магазин, способы оплаты';
    }

    protected function adminUrl(ActiveRecord $model): ?string
    {
        if (!\Yii::$app->request instanceof \yii\web\Request) {
            return null;
        }
        $route = \skeeks\cms\backend\helpers\BackendUrlHelper::createByParams([$model instanceof ShopDelivery ? '/shop/admin-delivery/update' : '/shop/admin-pay-system/update', 'pk' => $model->id]);
        return \yii\helpers\Url::to($route->url, true);
    }

    // Общее

    /** Право, сайт и имена параметров — до любого чтения. */
    protected function access(array $arguments, array $known)
    {
        if (!\Yii::$app->user->id || !\Yii::$app->user->can(CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)) {
            throw new UserException('Настройки магазина, доставку и оплату меняет только администратор, как в администрировании.');
        }
        $site = \Yii::$app->skeeks->site;
        if (!$site) {
            throw new UserException('Сайт не определён.');
        }
        if (isset($arguments['cms_site_id']) && $this->number($arguments['cms_site_id']) !== (int)$site->id) {
            throw new UserException("Настройки магазина доступны только у сайта, на адрес которого пришёл запрос, — cms_site_id={$site->id}. Для другого сайта обратитесь по его адресу.");
        }
        if ($unknown = array_diff(array_keys($arguments), $known, ['cms_site_id'])) {
            throw new UserException('Нет параметра '.implode(', ', array_map([ShopHandlerSettings::class, 'label'], $unknown)).'. '.($known ? 'Есть: '.implode(', ', $known).'. Ничего не изменено.' : 'Чтение параметров не требует.'));
        }
        return $site;
    }

    /** Ошибка базы или чужого кода несёт в тексте значения настроек, среди них ключи: наружу и в журнал идёт только её место. */
    protected function guarded(callable $call): array
    {
        try {
            return $call();
        } catch (UserException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Yii::error('Настройки магазина: '.get_class($e).' в '.basename($e->getFile()).':'.$e->getLine(), static::class);
            throw new UserException('Настройки магазина: внутренняя ошибка, место записано в журнал сайта. Ничего не изменено.');
        }
    }

    /** @return ActiveRecord[] способы этого сайта по порядку */
    protected function items(string $class, int $siteId): array
    {
        return $class::find()->andWhere([$class::tableName().'.cms_site_id' => $siteId])->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC])->all();
    }

    protected function shopSite(int $siteId): ?ShopSite
    {
        return ShopSite::findOne($siteId);
    }

    /** Как в администрировании: у сайта, где настройки ещё не открывали, их создаёт первое сохранение. */
    protected function newShopSite(int $siteId): ShopSite
    {
        $shop = new ShopSite();
        $shop->loadDefaultValues();
        $shop->id = $siteId;
        return $shop;
    }

    protected function store(ActiveRecord $model, array $names): void
    {
        $names = array_merge($names, array_filter(['updated_at', 'updated_by'], [$model, 'hasAttribute']));
        if (!$model->save(false, $model->isNewRecord ? null : $names)) {
            throw new UserException('Настройки не сохранились. Ничего не изменено.');
        }
    }

    /** @return array[] */
    protected function rows(array $arguments, string $name): array
    {
        $rows = $arguments[$name] ?? [];
        if (!is_array($rows) || ($rows && array_keys($rows) !== range(0, count($rows) - 1)) || count($rows) > self::MAX_ITEMS || array_filter($rows, static function ($row) { return !is_array($row) || !$row; })) {
            throw new UserException($name.' — список объектов, не больше '.self::MAX_ITEMS.'. Ничего не изменено.');
        }
        return $rows;
    }

    protected function money($value, string $where): float
    {
        $value = $value === null ? 0 : $value;
        if (is_bool($value) || !is_scalar($value) || !preg_match('~^\d{1,9}(\.\d{1,2})?$~', is_float($value) ? rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.') : (string)$value) || $value > self::MAX_MONEY) {
            throw new UserException($where.': нужно число от 0 до 999999999.99, не больше двух знаков после точки. Ничего не изменено.');
        }
        return (float)$value;
    }

    /** Номер записи или 0. */
    protected function number($value): int
    {
        return is_int($value) ? max(0, $value) : (is_string($value) && preg_match('~^[1-9]\d{0,9}$~', $value) ? (int)$value : 0);
    }

    protected function same(string $one, string $two): bool
    {
        return mb_strtolower(trim($one)) === mb_strtolower(trim($two));
    }

    protected function choices(array $allowed): string
    {
        return implode(', ', array_map(static function ($value, $title) { return $value.' ('.$title.')'; }, array_keys($allowed), $allowed));
    }

    /** Номера, которые база выдала только на время проверки, ничего не значат. */
    protected function withoutNumbers(array $result, array $made): array
    {
        foreach (['pay_systems', 'deliveries'] as $list) {
            foreach ($result[$list] as $no => $item) {
                if (isset($made[$list][$item['id']])) {
                    $result[$list][$no]['id'] = $result[$list][$no]['admin_url'] = null;
                }
                foreach ($item['pay_systems'] ?? [] as $key => $pay) {
                    if (isset($made['pay_systems'][$pay['id']])) {
                        $result[$list][$no]['pay_systems'][$key]['id'] = null;
                    }
                }
            }
        }
        $numbers = array_keys(($made['deliveries'] ?? []) + ($made['pay_systems'] ?? []));
        foreach ($numbers ? $result['warnings'] : [] as $no => $text) {
            $result['warnings'][$no] = preg_replace('~ id=('.implode('|', $numbers).')\b~', ' (новая)', $text);
        }
        return $result;
    }
}
