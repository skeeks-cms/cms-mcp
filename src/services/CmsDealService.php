<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsDealType;
use yii\base\Exception;
use yii\db\Expression;

class CmsDealService extends AbstractCmsService
{
    protected $writable = ['name', 'description', 'cms_deal_type_id', 'cms_user_id', 'cms_company_id', 'cms_lead_id', 'amount', 'currency_code', 'start_at', 'end_at', 'is_active', 'is_periodic', 'period', 'is_auto', 'bills', 'payments'];
    public function dealList(array $a): array
    {
        $q = CmsDeal::find()->forManager(\Yii::$app->user->identity);
        $this->applyFilters($q, CmsDeal::class, $a, ['cms_deal_type_id', 'cms_user_id', 'cms_company_id', 'cms_lead_id', 'is_active']);
        $this->applySearch($q, CmsDeal::class, $a, ['name', 'description']);
        $this->applyDateRange($q, CmsDeal::class, $a, 'start_at');
        if (!empty($a['overdue'])) { $q->andWhere(['is_active' => 1])->andWhere(['<', 'end_at', time()]); }
        $this->applyContractFilters($q, $a);
        $q->orderBy(['id' => SORT_DESC]);
        if (!$this->contractColumn()) { return $this->page($q, $a); }
        // One query tells which contracts of the page the employee sees.
        $limit = max(1, min(100, (int)($a['limit'] ?? 50)));
        $this->visibleContractIds((clone $q)->select(CmsDeal::tableName().'.cms_contract_id')->limit($limit)->offset(max(0, (int)($a['offset'] ?? 0)))->column());
        return $this->page($q->with('contract'), $a, function (CmsDeal $m) { return $this->withContract($m, $this->recordData($m)); });
    }
    public function dealGet(array $a): array { return $this->dealData($this->findAllowed(CmsDeal::class, $a)); }
    public function dealCreate(array $a): array { $m = new CmsDeal(); $m->loadDefaultValues(); return $this->mutate($m, $a); }
    public function dealUpdate(array $a): array { return $this->mutate($this->findAllowed(CmsDeal::class, $a), $a); }
    public function dealStats(array $a): array { $groups = ['type' => 'cms_deal_type_id', 'company' => 'cms_company_id', 'active' => 'is_active']; $metrics = ['count' => 'COUNT(*)', 'amount' => 'SUM(amount)']; $g = $a['group_by'] ?? 'type'; $m = $a['metric'] ?? 'count'; if (!isset($groups[$g], $metrics[$m])) { throw new Exception('Unsupported deal statistics slice.'); } $q = CmsDeal::find()->forManager(\Yii::$app->user->identity); $this->applyFilters($q, CmsDeal::class, $a, ['cms_deal_type_id', 'cms_user_id', 'cms_company_id', 'cms_lead_id', 'is_active']); $this->applyDateRange($q, CmsDeal::class, $a, 'start_at'); if (!empty($a['overdue'])) { $q->andWhere(['is_active' => 1])->andWhere(['<', 'end_at', time()]); } $f = CmsDeal::tableName().'.'.$groups[$g]; return ['group_by' => $g, 'metric' => $m, 'items' => $q->select(['group_value' => $f, 'value' => new Expression($metrics[$m])])->groupBy($f)->asArray()->all()]; }
    public function typeList(array $a): array { return $this->page(CmsDealType::find()->orderBy(['id' => SORT_ASC]), $a); }
    public function typeGet(array $a): array { return $this->recordData($this->find(CmsDealType::class, $a)); }
    public function typeCreate(array $a): array { $m = new CmsDealType(); $m->loadDefaultValues(); return $this->mutateType($m, $a); }
    public function typeUpdate(array $a): array { return $this->mutateType($this->find(CmsDealType::class, $a), $a); }
    protected function mutate(CmsDeal $m, array $a): array { $this->applyWritable($m, $a, $this->writable); $this->applyContract($m, $a); return $this->dealData($this->save($m, 'Deal validation failed')); }
    protected function dealData(CmsDeal $m): array { $relations = ['company', 'user', 'dealType']; if (class_exists('skeeks\\cms\\shop\\models\\ShopBill')) { $relations[] = 'bills'; $relations[] = 'payments'; } return $this->withContract($m, $this->withRelations($m, $relations)); }
    protected function mutateType(CmsDealType $m, array $a): array { $this->applyWritable($m, $a, $m->safeAttributes()); return $this->recordData($this->save($m, 'Deal type validation failed')); }

    /** `cms_deal.cms_contract_id` exists (skeeks/cms Д1-2); an older core has neither the method nor the column. */
    protected function contractColumn(): bool
    {
        return method_exists(CmsDeal::class, 'hasContractColumn') && CmsDeal::hasContractColumn();
    }

    /**
     * The contract of the service is written through the model: CmsDeal::validateContract() checks the client
     * and what the employee may choose. A contract he does not see is refused here, with one text for a
     * hidden and a missing id, before the model would tell them apart.
     */
    protected function applyContract(CmsDeal $m, array $a): void
    {
        $source = array_merge($a, (array)($a['attributes'] ?? []));
        if (!array_key_exists('cms_contract_id', $source)) { return; }
        if (!$this->contractColumn()) {
            throw new Exception('cms_contract_id: связь услуги с договором на этом сайте ещё не подключена — обновите skeeks/cms и примените миграции.');
        }
        $id = (int)$source['cms_contract_id'] ?: null;
        if ($id && $id !== (int)$m->getOldAttribute('cms_contract_id') && !$this->visibleContractIds([$id])) {
            throw new Exception('cms_contract_id: этот договор недоступен — выберите договор из cms_contract_list с available_for_deal_id.');
        }
        $m->cms_contract_id = $id;
    }

    /** Filters of the list: `contract_control` (CmsDealQuery::contractControl()) and a contract the employee sees. */
    protected function applyContractFilters($q, array $a): void
    {
        $f = array_merge((array)($a['filters'] ?? []), $a);
        $control = $f['contract_control'] ?? null;
        $contractId = (int)($f['cms_contract_id'] ?? 0);
        if (($control === null || $control === '') && !$contractId) { return; }
        if (!$this->contractColumn()) {
            throw new Exception('contract_control: связь услуги с договором на этом сайте ещё не подключена — обновите skeeks/cms и примените миграции.');
        }
        if ($control !== null && $control !== '') {
            $controls = array_keys(\skeeks\cms\models\queries\CmsDealQuery::contractControls());
            if (!is_string($control) || !in_array($control, $controls, true)) { throw new Exception('contract_control: '.implode(', ', $controls).'.'); }
            $q->contractControl($control);
        }
        if ($contractId) {
            // A hidden contract is not a filter either: it would tell which services are under it.
            if (!$this->visibleContractIds([$contractId])) { throw new Exception('cms_contract_id: договор не найден или недоступен.'); }
            $q->andWhere([CmsDeal::tableName().'.cms_contract_id' => $contractId]);
        }
    }

    /** Adds `contract` — the contract in a few fields when the employee sees it (recordData() already hid the id otherwise). */
    protected function withContract(CmsDeal $m, array $data): array
    {
        if (!$this->contractColumn()) { return $data; }
        $data['contract'] = !empty($data['cms_contract_id']) && $m->contract ? $this->contractBrief($m->contract) : null;
        return $data;
    }
}
