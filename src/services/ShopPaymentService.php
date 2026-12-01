<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\shop\models\ShopBill2payment;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\payment\PaymentAllocator;
use skeeks\cms\models\CmsUser;
use skeeks\cms\rbac\CmsManager;
use yii\base\Exception;
use yii\db\ActiveQuery;
use yii\db\Expression;

class ShopPaymentService extends AbstractCmsService
{
    public function paymentList(array $a): array
    {
        return $this->page($this->paymentQuery($a)->orderBy(['id' => SORT_DESC]), $a);
    }
    public function paymentGet(array $a): array
    {
        $m = $this->findAllowed(ShopPayment::class, $a);
        $result = $this->withRelations($m, ['company', 'cmsUser', 'bills', 'deals', 'senderContractor', 'receiverContractor']);
        if (class_exists(PaymentAllocator::class)) {
            $result['allocation'] = $this->allocationData($m);
        }
        return $result;
    }

    /**
     * Разноска платежа по счетам (П4б). Без confirm — предпросмотр (изменения
     * откатываются), с confirm=true и idempotency_key — запись; повтор с тем же
     * ключом возвращает прежний итог.
     */
    public function paymentAllocate(array $a): array
    {
        if (!class_exists(PaymentAllocator::class)) {
            throw new Exception('Разноска платежей недоступна: обновите skeeks/cms-shop.');
        }
        /** @var ShopPayment $m */
        $m = $this->findAllowed(ShopPayment::class, $a);
        $confirm = !empty($a['confirm']);
        $key = trim((string)($a['idempotency_key'] ?? ''));
        if ($confirm && ($key === '' || mb_strlen($key) > 120)) {
            throw new Exception('Для записи нужен idempotency_key (до 120 символов): повтор с тем же ключом ничего не меняет.');
        }
        $mode = (string)($a['mode'] ?? (isset($a['amounts']) ? 'manual' : 'auto'));
        if (!in_array($mode, ['auto', 'manual'], true)) {
            throw new Exception('mode: auto или manual.');
        }
        $eventKey = 'api:'.$m->id.':'.($confirm ? $key : \Yii::$app->security->generateRandomString(16));

        $allocator = new PaymentAllocator();
        $db = ShopPayment::getDb();
        $tx = $db->beginTransaction();
        try {
            $result = $mode === 'auto'
                ? $allocator->auto($m, $eventKey, null, PaymentAllocator::SOURCE_API)
                : $allocator->manual($m, (array)($a['amounts'] ?? []), $eventKey, PaymentAllocator::SOURCE_API);
            $m->refresh();
            $data = $this->allocationData($m);
            if ($confirm) {
                $tx->commit();
            } else {
                $tx->rollBack();
            }
        } catch (\Throwable $e) {
            if ($tx->getIsActive()) {
                $tx->rollBack();
            }
            throw $e;
        }

        return [
            'saved'      => $confirm,
            'repeated'   => !empty($result['repeated']),
            'allocation' => $data,
            'note'       => $confirm ? 'Разноска сохранена.' : 'Предпросмотр: ничего не сохранено. Повторите с confirm=true и idempotency_key, чтобы сохранить.',
        ];
    }

    protected function allocationData(ShopPayment $m): array
    {
        if (!PaymentAllocator::isReady()) {
            return ['mode' => 'legacy', 'bills' => [], 'about' => 'Суммы разноски недоступны: миграция cms-shop не применена.'];
        }
        $bills = [];
        $links = ShopBill2payment::find()->andWhere(['shop_payment_id' => $m->id])->with('bill')->all();
        $billTable = \skeeks\cms\shop\models\ShopBill::tableName();
        $visible = array_map('intval', \skeeks\cms\shop\models\ShopBill::find()->forManager(\Yii::$app->user->identity)
            ->select($billTable.'.id')->andWhere([$billTable.'.id' => array_map(function ($l) { return (int)$l->shop_bill_id; }, $links) ?: [0]])->column());
        foreach ($links as $link) {
            $bill = $link->bill;
            // Счёт, недоступный сотруднику: только факт связи, без сумм.
            if (!in_array((int)$link->shop_bill_id, $visible, true)) {
                $bills[] = ['shop_bill_id' => (int)$link->shop_bill_id, 'hidden' => true];
                continue;
            }
            $bills[] = [
                'shop_bill_id' => (int)$link->shop_bill_id,
                'amount'       => $link->amount === null ? null : round((float)$link->amount, 2),
                'source'       => $link->source,
                'bill_amount'  => $bill ? round((float)$bill->amount, 2) : null,
                'bill_paid'    => $bill ? (bool)$bill->paid_at : null,
                'bill_paid_amount' => $bill ? $bill->paidTotal : null,
                // Плательщик счёта ≠ плательщику платежа: исправить можно, пока нет документов.
                'payer_mismatch' => ($bill && class_exists('skeeks\\cms\\shop\\payment\\PayerCheck') && ($pm = \skeeks\cms\shop\payment\PayerCheck::mismatch($bill, $m)))
                    ? ['bill_payer_id' => $bill->sender_contractor_id ? (int)$bill->sender_contractor_id : null, 'payment_payer_id' => (int)$pm['payer']->id, 'has_documents' => $pm['hasDocuments']]
                    : null,
            ];
        }

        return [
            'mode'             => $m->allocated_amount === null ? (PaymentAllocator::isLegacyPayment($m) ? 'legacy' : 'not_allocated') : 'amounts',
            'allocated_amount' => $m->allocated_amount === null ? null : round((float)$m->allocated_amount, 2),
            'free_amount'      => PaymentAllocator::freeAmount($m),
            'bills'            => $bills,
            'about'            => 'amount=null у связи — старая запись: весь платёж засчитан в счёт, как раньше. free_amount входящего платежа — аванс клиента.',
        ];
    }
    public function paymentCreate(array $a): array { $m = new ShopPayment(); $m->loadDefaultValues(); return $this->mutate($m, $a); }
    public function paymentUpdate(array $a): array { return $this->mutate($this->findAllowed(ShopPayment::class, $a), $a); }
    public function paymentStats(array $a): array
    {
        $groups = ['company' => 'cms_company_id', 'user' => 'cms_user_id', 'site' => 'cms_site_id', 'currency' => 'currency_code'];
        $g = $a['group_by'] ?? 'company';
        if (!isset($groups[$g])) {
            throw new Exception('Unsupported payment group_by.');
        }
        $q = $this->paymentQuery($a);
        $f = ShopPayment::tableName().'.'.$groups[$g];
        return ['group_by' => $g, 'items' => $q->select(['group_value' => $f, 'count' => new Expression('COUNT(*)'), 'amount' => new Expression('SUM(amount)')])->groupBy($f)->asArray()->all()];
    }

    protected function paymentQuery(array $a): ActiveQuery
    {
        if (!\Yii::$app->user->identity) {
            throw new Exception('Authentication is required.');
        }
        // Always retain the OAuth viewer's scope when adding another worker's scope.
        $q = $this->managerQuery(ShopPayment::class);
        $filters = array_merge((array)($a['filters'] ?? []), $a);
        if (isset($filters['available_for_user_id']) && $filters['available_for_user_id'] !== '') {
            $id = filter_var($filters['available_for_user_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                throw new Exception('available_for_user_id must be a positive employee id.');
            }
            if ((int)\Yii::$app->user->id !== $id && !\Yii::$app->user->can(CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)) {
                throw new Exception('Only an administrator can select another employee.');
            }
            $worker = CmsUser::find()->isWorker()->andWhere(['id' => $id])->one();
            if (!$worker) {
                throw new Exception('Employee not found.');
            }
            $q->forManager($worker);
        }
        $this->applyFilters($q, ShopPayment::class, $a, ['cms_site_id', 'cms_company_id', 'cms_user_id', 'currency_code']);
        $this->applySearch($q, ShopPayment::class, $a, ['comment', 'external_id']);
        $this->applyDateRange($q, ShopPayment::class, $a, 'created_at');
        return $q;
    }
    protected function mutate(ShopPayment $m, array $a): array { $this->applyWritable($m, $a, $m->safeAttributes()); return $this->withRelations($this->save($m, 'Payment validation failed'), ['company', 'cmsUser', 'bills', 'deals']); }
}
