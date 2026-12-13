<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\contract\ContractActionForm;
use skeeks\cms\contract\ContractService;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractFile;
use skeeks\cms\models\CmsContractSend;
use skeeks\cms\models\CmsContractType;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\queries\CmsContractQuery;
use yii\base\Exception;

/**
 * Contracts of the CRM («Договоры», skeeks/cms step Д1) for MCP/REST.
 *
 * The same path as the screen: records only through CmsContractQuery::forManager() of the OAuth
 * employee, create/update through the validated model (`save()`), every mark through
 * contract\ContractActionForm → contract\ContractService. Nothing here writes a mark, a status
 * or a file directly; the dated system actions (prolong, endRefusal) and deleting are not exposed.
 * Files are read only: attaching goes through the upload area of a form (see AGENTS.md).
 */
class CmsContractService extends AbstractCmsService
{
    /** Fields a person fills in the form. */
    protected $writable = [
        'cms_company_id', 'cms_user_id', 'cms_contract_type_id', 'replaces_contract_id', 'our_contractor_id', 'contractor_id',
        'worker_id', 'number', 'contract_date', 'subject', 'comment', 'is_auto_prolong', 'prolong_months', 'notice_days', 'remind_days',
    ];

    /** Day fields: «2026-12-10» or a unix time, stored as the midnight of the day (CmsContract::dayTimeZone()). */
    protected $dayFields = ['start_at', 'end_at'];

    /** Written only by the actions (cms_contract_action) or by the system. */
    protected $actionOnly = [
        'signed_our_at', 'signed_party_at', 'sent_at', 'send_method', 'refusal_at', 'refusal_side', 'ends_at_planned',
        'terminated_at', 'termination_reason', 'snapshot_at',
    ];

    /** API action => ContractService action. */
    public static function actions(): array
    {
        return [
            'sent' => ContractService::ACTION_SENT,
            'signed_our' => ContractService::ACTION_SIGN_OUR,
            'signed_party' => ContractService::ACTION_SIGN_PARTY,
            'refusal' => ContractService::ACTION_REFUSE,
            'terminate' => ContractService::ACTION_TERMINATE,
            'reopen' => ContractService::ACTION_REOPEN,
        ] + (defined(ContractService::class.'::ACTION_UNREPLACE') ? ['unreplace' => ContractService::ACTION_UNREPLACE] : []);
    }

    /** The package code may be installed before the migration of the contracts. */
    protected function requireReady(): void
    {
        if (!CmsContract::ready()) {
            throw new Exception('Договоры на этом сайте ещё не подключены: примените миграции skeeks/cms.');
        }
    }

    protected function query(): CmsContractQuery
    {
        return CmsContract::find()->forManager(\Yii::$app->user->identity)->cmsSite();
    }

    protected function findContract(array $a): CmsContract
    {
        $this->requireReady();
        $id = (int)($a['id'] ?? 0);
        if (!$id) {
            throw new Exception('id is required.');
        }
        $model = $this->query()->andWhere([CmsContract::tableName().'.id' => $id])->one();
        if (!$model) {
            throw new Exception('Договор #'.$id.' не найден или недоступен.');
        }

        return $model;
    }

    // ------------------------------------------------------------------ read

    public function typeList(array $a): array
    {
        $this->requireReady();
        $query = CmsContractType::find()->cmsSite()->orderBy(['sort' => SORT_ASC, 'name' => SORT_ASC]);
        if (empty($a['include_inactive'])) {
            $query->andWhere(['is_active' => 1]);
        }

        return $this->page($query, $a);
    }

    public function contractList(array $a): array
    {
        $this->requireReady();
        $f = array_merge((array)($a['filters'] ?? []), $a);
        $t = CmsContract::tableName();
        $given = static fn(string $key) => array_key_exists($key, $f) && $f[$key] !== '' && $f[$key] !== null;

        if ($given('available_for_deal_id')) {
            // What may be chosen for this service: the one list of the form, the card window and the API.
            if (!CmsDeal::hasContractColumn()) {
                throw new Exception('available_for_deal_id: связь услуги с договором на этом сайте ещё не подключена.');
            }
            $deal = $this->findAllowed(CmsDeal::class, ['id' => (int)$f['available_for_deal_id']]);
            $query = $deal->availableContracts(\Yii::$app->user->identity)->cmsSite();
        } else {
            $query = $this->query();
        }

        foreach (['cms_company_id', 'cms_user_id', 'cms_contract_type_id', 'worker_id', 'our_contractor_id', 'contractor_id', 'child_kind'] as $attribute) {
            if ($given($attribute)) {
                $query->andWhere([$t.'.'.$attribute => $f[$attribute]]);
            }
        }
        // A related contract is a filter only when the employee sees it: otherwise the answer would tell
        // which of his documents belong to a hidden contract.
        foreach (['parent_id', 'replaces_contract_id'] as $attribute) {
            if ($given($attribute) && !$this->query()->andWhere([$t.'.id' => (int)$f[$attribute]])->exists()) {
                throw new Exception($attribute.': договор #'.(int)$f[$attribute].' не найден или недоступен.');
            }
        }
        if ($given('replaces_contract_id')) {
            $query->andWhere([$t.'.replaces_contract_id' => (int)$f['replaces_contract_id']]);
        }
        if ($given('send_method')) {
            $query->andWhere([$t.'.send_method' => $this->oneOf('send_method', $f['send_method'], array_keys(CmsContractSend::methods()))]);
        }
        if ($given('parent_id')) {
            $query->andWhere([$t.'.parent_id' => (int)$f['parent_id']]);
        } elseif (empty($f['with_children'])) {
            // As the list of the section: appendices and agreements are opened from their contract.
            $query->main();
        }
        if ($given('state')) {
            $query->state($this->oneOf('state', $f['state'], array_keys(CmsContract::states())));
        }
        if ($given('sign_state')) {
            $query->signed($this->oneOf('sign_state', $f['sign_state'], array_keys(CmsContract::signStates())));
        }
        if ($given('control')) {
            $query->control($this->oneOf('control', $f['control'], array_keys(CmsContractQuery::controls())));
        }
        if (!empty($f['q'])) {
            $query->search((string)$f['q']);
        }
        // The term: the last day of the contract, both borders included.
        if ($given('end_from')) {
            $query->andWhere(['>=', $t.'.end_at', $this->day($f['end_from'], 'end_from')]);
        }
        if ($given('end_to')) {
            $query->andWhere(['<=', $t.'.end_at', $this->day($f['end_to'], 'end_to')]);
        }
        if (!empty($f['without_term'])) {
            $query->andWhere([$t.'.end_at' => null]);
        }
        if ($given('date_from')) {
            $query->andWhere(['>=', $t.'.contract_date', $this->dayText($this->day($f['date_from'], 'date_from'))]);
        }
        if ($given('date_to')) {
            $query->andWhere(['<=', $t.'.contract_date', $this->dayText($this->day($f['date_to'], 'date_to'))]);
        }

        $sort = $this->oneOf('sort_by', $f['sort_by'] ?? 'id', ['id', 'created_at', 'contract_date', 'start_at', 'end_at', 'number']);
        $query->orderBy([$t.'.'.$sort => ($f['sort_direction'] ?? 'desc') === 'asc' ? SORT_ASC : SORT_DESC, $t.'.id' => SORT_DESC]);

        // The related contracts of the page (the parent of a child document, the replaced contract) the employee
        // sees — in one query for the whole page, not one or two per row.
        $limit = max(1, min(100, (int)($a['limit'] ?? 50)));
        $offset = max(0, (int)($a['offset'] ?? 0));
        $relatedIds = [];
        foreach ((clone $query)->select([$t.'.parent_id', $t.'.replaces_contract_id'])->limit($limit)->offset($offset)->asArray()->all() as $row) {
            foreach (['parent_id', 'replaces_contract_id'] as $attribute) {
                if ($row[$attribute]) {
                    $relatedIds[(int)$row[$attribute]] = (int)$row[$attribute];
                }
            }
        }
        $this->relatedVisible = $relatedIds
            ? CmsContract::find()->forManager(\Yii::$app->user->identity)->andWhere([$t.'.id' => array_values($relatedIds)])->indexBy('id')->all() : [];
        try {
            return $this->page($query->with(['contractType', 'company', 'user', 'worker']), $a, function (CmsContract $model) {
                return $this->contractData($model, false);
            });
        } finally {
            $this->relatedVisible = null;
        }
    }

    /** @var CmsContract[]|null id => the related contracts of a list page the employee sees; null — not a list */
    protected $relatedVisible;

    /** The related contract when the employee sees it: from the page map of a list, otherwise by its own query. */
    protected function visibleRelated(CmsContract $m, string $attribute, $viewer): ?CmsContract
    {
        $id = (int)$m->{$attribute};
        if (!$id) {
            return null;
        }
        if ($this->relatedVisible !== null) {
            return $this->relatedVisible[$id] ?? null;
        }

        return $attribute === 'parent_id' ? $m->visibleParent($viewer) : $m->visibleReplaces($viewer);
    }

    public function contractGet(array $a): array
    {
        return $this->contractData($this->findContract($a), true);
    }

    // ----------------------------------------------------------------- write

    public function contractCreate(array $a): array
    {
        $this->requireReady();
        $source = $this->source($a);
        $this->refuseActionFields($source);

        $model = new CmsContract();
        $model->loadDefaultValues();
        $model->status = $this->oneOf('status', $source['status'] ?? CmsContract::STATUS_DRAFT, [CmsContract::STATUS_DRAFT, CmsContract::STATUS_ACTIVE]);

        if (!empty($source['parent_id'])) {
            // A child document: the side, the contractors and the kind are those of its contract (the model copies them).
            $parent = $this->query()->main()->andWhere([CmsContract::tableName().'.id' => (int)$source['parent_id']])->one();
            if (!$parent) {
                throw new Exception('Основной договор не найден или недоступен.');
            }
            $model->parent_id = (int)$parent->id;
            $model->child_kind = $this->oneOf('child_kind', $source['child_kind'] ?? '', array_keys(CmsContract::childKinds()));
            $model->cms_contract_type_id = (int)$parent->cms_contract_type_id;
        } else {
            $model->cms_contract_type_id = (int)($source['cms_contract_type_id'] ?? 0) ?: $this->defaultTypeId();
            if (!array_key_exists('our_contractor_id', $source)) {
                $model->our_contractor_id = CmsContract::defaultOurContractorId();
            }
            // As the form: the kind gives the term and the prolongation, the request replaces what it names.
            if (array_key_exists('start_at', $source)) {
                $model->start_at = $this->day($source['start_at'], 'start_at');
            }
            $model->applyTypeDefaults();
        }
        if (!array_key_exists('contract_date', $source)) {
            $model->contract_date = $this->dayText(CmsContract::today());
        }
        $this->fill($model, $source);

        return $this->persist($model);
    }

    public function contractUpdate(array $a): array
    {
        $model = $this->findContract($a);
        $source = $this->source($a);
        $this->refuseActionFields($source);
        foreach (['status', 'parent_id', 'child_kind'] as $attribute) {
            if (array_key_exists($attribute, $source) && (string)$source[$attribute] !== (string)$model->{$attribute}) {
                throw new Exception($attribute === 'status'
                    ? 'status: статус договора меняется действиями — cms_contract_action.'
                    : $attribute.': документ нельзя перенести в другой договор или сменить его вид.');
            }
        }
        if ($reason = ContractService::instance()->denyReason(ContractService::ACTION_UPDATE, $model)) {
            throw new Exception($reason);
        }
        $this->fill($model, $source);

        return $this->persist($model);
    }

    public function contractAction(array $a): array
    {
        $model = $this->findContract($a);
        $actions = static::actions();
        $name = (string)($a['action'] ?? '');
        if (!isset($actions[$name])) {
            throw new Exception('action: '.implode(', ', array_keys($actions)).'.');
        }

        // The window of the card: the same form says everything the service would refuse.
        $form = new ContractActionForm(['contract' => $model, 'action' => $actions[$name]]);
        $input = [];
        foreach (['method', 'edo_operator', 'edo_external_id', 'recipient', 'comment', 'side', 'reason'] as $attribute) {
            if (array_key_exists($attribute, $a)) {
                $input[$attribute] = $a[$attribute];
            }
        }
        if (array_key_exists('cms_storage_file_id', $a)) {
            $input['storage_file_id'] = (int)$a['cms_storage_file_id'] ?: null;
        }
        // «Подписан нами при отправке»: only on request (off by default) and only for a sending through ЭДО.
        if (!empty($a['sign_our'])) {
            if ($name !== 'sent' || ($a['method'] ?? null) !== CmsContractSend::METHOD_EDO || !$form->hasProperty('sign_our')) {
                throw new Exception('sign_our: '.(defined(CmsContract::class.'::SIGN_WITH_SEND_ERROR') ? CmsContract::SIGN_WITH_SEND_ERROR
                    : 'подпись вместе с отправкой отмечается только при отправке через ЭДО.'));
            }
            // A contract we have signed already just gets the sending, as in the window.
            $input['sign_our'] = 1;
        }
        // «Чем подтверждается» of the second signature: the API attaches no file, so a named ЭДО document is the choice.
        // The operator is what names the document; the number or a link (edo_external_id) is optional.
        if (in_array($name, ['signed_our', 'signed_party'], true)
            && (trim((string)($a['edo_operator'] ?? '')) !== '' || trim((string)($a['edo_external_id'] ?? '')) !== '')
            && defined(ContractActionForm::class.'::PROOF_EDO')) {
            $input['proof'] = ContractActionForm::PROOF_EDO;
        }
        foreach (['date', 'ends_at'] as $attribute) {
            if (array_key_exists($attribute, $a) && $a[$attribute] !== null && $a[$attribute] !== '') {
                $input[$attribute] = $this->day($a[$attribute], $attribute);
            }
        }
        $form->setAttributes($input);
        if (!$form->validate()) {
            throw new Exception($this->actionErrors($form));
        }

        if (empty($a['confirm'])) {
            return [
                'requires_confirmation' => true,
                'action' => $name,
                'message' => $this->actionPreview($name, $model, $form),
                'confirm_with' => ['confirm' => true],
                'contract' => $this->contractBrief($model),
            ];
        }

        if (!$form->apply()) {
            throw new Exception($this->actionErrors($form));
        }

        return ['applied' => $name] + $this->contractData(CmsContract::findOne((int)$model->id), true);
    }

    /**
     * The refusal of the window as the API tells it. The file of the contract (skeeks/cms Д1-15) is attached in
     * the card: the API attaches no files, so the refusal says where to do it.
     */
    protected function actionErrors(ContractActionForm $form): string
    {
        $errors = array_values($form->getFirstErrors());
        $text = implode(' ', $errors);
        if (defined(CmsContract::class.'::CONTRACT_FILE_ERROR') && in_array(CmsContract::CONTRACT_FILE_ERROR, $errors, true)) {
            $text .= ' Файл прикрепляется в карточке договора в CRM: через API файлы не прикладываются.';
        }

        return $text;
    }

    /** The name of an ЭДО operator given as a code or a free text (an older core has no list: the text itself). */
    protected function edoOperatorName($value): string
    {
        return class_exists(\skeeks\cms\edo\EdoOperators::class) ? \skeeks\cms\edo\EdoOperators::name($value) : trim((string)$value);
    }

    /** What the action will do — for the person who confirms it. */
    protected function actionPreview(string $name, CmsContract $model, ContractActionForm $form): string
    {
        $what = $model->asText();
        $date = CmsContract::formatDay((int)$form->date);
        switch ($name) {
            case 'sent':
                return $what.': будет отмечена отправка '.$date.' ('.mb_strtolower((string)(CmsContractSend::methods()[$form->method] ?? $form->method)).')'
                    .($model->snapshot_at ? '.' : '; реквизиты сторон будут зафиксированы.')
                    .' CRM письмо не отправляет: это запись о том, что договор уже отправлен человеком.'
                    .(method_exists($form, 'signsWithSend') && $form->signsWithSend()
                        ? ' Вместе с отправкой будет отмечена подпись нашей стороны '.$date.'.'
                        .($model->signed_party_at && $model->status === CmsContract::STATUS_DRAFT ? ' Это вторая подпись: документ станет действующим.' : '')
                        : '');
            case 'signed_our':
            case 'signed_party':
                $text = $what.': будет отмечена подпись '.($name === 'signed_our' ? 'нашей стороны' : 'контрагента').' '.$date.'.';
                if ($form->isSecondSignature() && $model->status === CmsContract::STATUS_DRAFT) {
                    $text .= ' Это вторая подпись: документ станет действующим'.($model->start_at ? '.' : ' с '.$date.'.');
                }
                if (method_exists($form, 'proofByEdo') && $form->proofByEdo()) {
                    $text .= ' Подтверждение — документ в ЭДО ('.trim($this->edoOperatorName($form->edo_operator)
                            .(trim((string)$form->edo_external_id) !== '' ? ' № '.$form->edo_external_id : ''))
                        .'): вместе с подписью будет записана отправка через ЭДО '.$date.'.';
                }

                return $text.($model->snapshot_at ? '' : ' Реквизиты сторон будут зафиксированы.');
            case 'refusal':
                return $what.': будет отмечен отказ от '.$date.' ('.($form->side === CmsContract::SIDE_OUR ? 'заявили мы' : 'заявил контрагент')
                    .'), договор действует до '.CmsContract::formatDay((int)$form->ends_at).' и после этого дня прекращается.';
            case 'terminate':
                $drafts = (int)$model->getChildren()->andWhere(['status' => CmsContract::STATUS_DRAFT])->count();

                return $what.': будет расторгнут '.$date.'.'.($drafts ? ' Черновиков приложений и соглашений будет закрыто: '.$drafts.'.' : '')
                    .' Вернуть договор в работу после этого может только администратор.';
            case 'reopen':
                // A sent draft nobody signed: the return is a recall of its sending (ContractService::recallsSend()).
                if (method_exists($service = ContractService::instance(), 'recallsSend') && $service->recallsSend($model)) {
                    return $what.': отправка будет отмечена отозванной — запись о ней останется в истории отправок (recalled=true), договор снова будет считаться неотправленным,'
                        .' зафиксированные реквизиты будут сняты; файл можно изменить и отправить заново. Контрагенту CRM ничего не сообщает.';
                }

                return $what.': вернётся в черновик, отметки подписей, отказа и расторжения и зафиксированные реквизиты будут сняты; история отправок останется.'
                    .' Если после этого изменить сторону или реквизиты, прежние подписанные экземпляры и отправки подпись подтверждать перестанут.'
                    .($model->replaces_contract_id && !$model->parent_id
                        ? ' Договор, который он заменил, сам не восстановится: его замена отменяется отдельно (unreplace).' : '');
            case 'unreplace':
                $last = method_exists($model, 'getOwnLastDay') ? $model->getOwnLastDay() : null;

                return $what.': отметка о замене другим договором будет снята, договор снова действует по своему сроку — '
                    .($last ? 'по '.CmsContract::formatDay($last) : 'бессрочно').'.';
        }

        return $what;
    }

    // --------------------------------------------------------------- helpers

    protected function source(array $a): array
    {
        $source = array_merge($a, (array)($a['attributes'] ?? []));
        unset($source['attributes']);

        return $source;
    }

    /** Marks and the snapshot are never written from arguments. */
    protected function refuseActionFields(array $source): void
    {
        foreach ($this->actionOnly as $attribute) {
            if (array_key_exists($attribute, $source)) {
                throw new Exception($attribute.': отметки договора ставятся действиями — cms_contract_action.');
            }
        }
        foreach (['files', 'newFiles', 'fileRoles', 'new_files', 'file_roles'] as $attribute) {
            if (array_key_exists($attribute, $source)) {
                throw new Exception($attribute.': файлы договора через API не прикрепляются и не меняются — это делается в разделе «Договоры».');
            }
        }
    }

    protected function fill(CmsContract $model, array $source): void
    {
        $writable = $this->writable;
        if ($model->parent_id) {
            // A child keeps the side, the contractors and the kind of its contract.
            $writable = array_diff($writable, ['cms_company_id', 'cms_user_id', 'cms_contract_type_id', 'our_contractor_id', 'contractor_id', 'replaces_contract_id']);
        }
        foreach ($writable as $attribute) {
            if (array_key_exists($attribute, $source)) {
                $model->{$attribute} = $source[$attribute];
            }
        }
        foreach ($this->dayFields as $attribute) {
            if (array_key_exists($attribute, $source)) {
                $model->{$attribute} = $this->day($source[$attribute], $attribute);
            }
        }
        // An additional agreement may change the term of its contract (the optional block of its form).
        foreach (['parent_start_at' => 'parentStartAt', 'parent_end_at' => 'parentEndAt'] as $argument => $property) {
            if (array_key_exists($argument, $source)) {
                $model->{$property} = $this->day($source[$argument], $argument);
            }
        }
    }

    protected function persist(CmsContract $model): array
    {
        $transaction = \Yii::$app->db->beginTransaction();
        try {
            $this->save($model, 'Договор не сохранён');
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        $data = $this->contractData(CmsContract::findOne((int)$model->id), true);
        if ($model->hasNumberDuplicate()) {
            $data['warnings'][] = 'Такой номер уже есть у другого договора этого вида.';
        }

        return $data;
    }

    /** The only active kind of the site; several — the caller chooses. */
    protected function defaultTypeId(): int
    {
        $ids = CmsContractType::find()->cmsSite()->andWhere(['is_active' => 1])->select('id')->limit(2)->column();
        if (count($ids) !== 1) {
            throw new Exception('cms_contract_type_id: укажите вид договора из cms_contract_type_list.');
        }

        return (int)$ids[0];
    }

    protected function oneOf(string $field, $value, array $allowed): string
    {
        if (!is_scalar($value) || !in_array((string)$value, $allowed, true)) {
            throw new Exception($field.': '.implode(', ', $allowed).'.');
        }

        return (string)$value;
    }

    /**
     * «2026-12-10» or a unix time (an integer of at least 9 digits) → the midnight of that day in the
     * zone of the date fields; empty → null. Nothing else is a date: no relative words, no other formats.
     */
    protected function day($value, string $field): ?int
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return null;
        }
        $zone = CmsContract::dayTimeZone();
        if (is_int($value) || (is_string($value) && ctype_digit($value) && strlen($value) >= 9)) {
            return (new \DateTimeImmutable('@'.(int)$value))->setTimezone($zone)->setTime(0, 0)->getTimestamp();
        }
        // Only a real calendar day: «2026-02-30» and «tomorrow» are refused, not turned into some day.
        $text = is_string($value) ? trim($value) : '';
        $date = preg_match('~^\d{4}-\d{2}-\d{2}$~', $text) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $text, $zone) : false;
        if (!$date || $date->format('Y-m-d') !== $text) {
            throw new Exception($field.': дата указана неверно, нужен вид 2026-12-10.');
        }

        return $date->getTimestamp();
    }

    protected function dayText($day): ?string
    {
        return $day ? (new \DateTimeImmutable('@'.(int)$day))->setTimezone(CmsContract::dayTimeZone())->format('Y-m-d') : null;
    }

    // ------------------------------------------------------------- serialize

    protected function contractData(CmsContract $m, bool $full): array
    {
        $data = $this->recordData($m) + $this->contractBrief($m);
        // A related contract the employee does not see: only that it exists — no id, no number.
        $data['is_child'] = (bool)$m->parent_id;
        $viewer = \Yii::$app->user->identity;
        $parent = $this->visibleRelated($m, 'parent_id', $viewer);
        $replaces = $this->visibleRelated($m, 'replaces_contract_id', $viewer);
        $data['parent_hidden'] = $m->parent_id && !$parent;
        $data['replaces_hidden'] = $m->replaces_contract_id && !$replaces;
        if ($data['parent_hidden']) {
            unset($data['parent_id']);
        }
        if ($data['replaces_hidden']) {
            unset($data['replaces_contract_id']);
        }
        $data['sign_state_name'] = (string)(CmsContract::signStates()[$m->signState] ?? $m->signState);
        $data['last_day'] = $this->dayText($m->getLastDay());
        // Replaced by another contract: the last day because of it (the day before the new one starts). The new
        // contract itself is in replaced_by — only when the employee sees it.
        if (method_exists($m, 'getReplacedLastDay')) {
            $data['replaced_end_date'] = $this->dayText($m->getReplacedLastDay());
        }
        // The day fields once more as «2026-12-10» in the zone of the date fields.
        foreach (['start_at' => 'start_date', 'end_at' => 'end_date', 'sent_at' => 'sent_date', 'signed_our_at' => 'signed_our_date', 'signed_party_at' => 'signed_party_date',
                     'refusal_at' => 'refusal_date', 'ends_at_planned' => 'ends_planned_date', 'terminated_at' => 'terminated_date'] as $attribute => $key) {
            $data[$key] = $this->dayText($m->{$attribute});
        }
        $data['type'] = $m->contractType ? ['id' => (int)$m->contractType->id, 'name' => (string)$m->contractType->name] : null;
        $data['company'] = $m->company ? ['id' => (int)$m->company->id, 'name' => (string)$m->company->name] : null;
        $data['user'] = $this->userReference($m->user);
        $data['worker'] = $this->userReference($m->worker);
        if (!$full) {
            return $data;
        }

        $data['our_requisites'] = $m->getOurRequisites();
        $data['party_requisites'] = $m->getPartyRequisites();
        $data['has_sign_proof'] = $m->hasSignProof();
        // The contract itself is in the CRM (skeeks/cms Д1-15): without its file nothing is sent or signed.
        if (method_exists($m, 'hasContractFile')) {
            $data['has_contract_file'] = $m->hasContractFile();
        }

        $data['files'] = [];
        foreach ($m->contractFiles as $file) {
            $stored = $file->storageFile;
            if (!$stored) {
                continue;
            }
            $data['files'][] = [
                'cms_storage_file_id' => (int)$stored->id,
                'role' => (string)$file->role,
                'role_name' => CmsContractFile::roleName($file->role),
                // A copy signed before the sides were changed: kept, confirms nothing.
                'stale' => (bool)$file->isStale,
                'name' => (string)($stored->original_name ?: $stored->fileName),
                'size' => (int)$stored->size,
                'mime_type' => (string)$stored->mime_type,
                // The download of the contract card: it checks the access to the contract and needs the
                // session of the employee in the CRM. The permanent public address of the storage is not given.
                'download_url' => \skeeks\cms\controllers\AdminCmsContractController::fileUrl($m, (int)$stored->id, true),
            ];
        }

        $data['sends'] = array_map(function (CmsContractSend $send) {
            // The operator: the stored value (a code of the common list, or the name of another operator), its code and its name.
            return $this->recordData($send) + ['method_name' => (string)$send->methodName, 'sent_date' => $this->dayText($send->sent_at),
                    // Made before the sides were changed: stays in the history, confirms nothing.
                    'stale' => (bool)$send->isStale,
                    // Recalled: the contract was returned to work before any signature; the row stays in the history.
                    'recalled' => (bool)($send->hasAttribute('recalled_at') && $send->recalled_at)]
                + ($send->method === CmsContractSend::METHOD_EDO && class_exists(\skeeks\cms\edo\EdoOperators::class)
                    ? ['edo_operator_code' => \skeeks\cms\edo\EdoOperators::code($send->edo_operator), 'edo_operator_name' => \skeeks\cms\edo\EdoOperators::name($send->edo_operator)]
                    : []);
        }, $m->sends);

        $data['parent'] = $m->parent_id ? ($parent ? $this->contractBrief($parent) : ['hidden' => true]) : null;
        // As the card: the appendices and agreements the employee sees, and how many he does not.
        $children = $m->visibleChildren($viewer)->all();
        $data['children'] = array_map([$this, 'contractBrief'], $children);
        $data['children_hidden'] = max(0, (int)$m->getChildren()->count() - count($children));
        $data['replaces'] = $m->replaces_contract_id ? ($replaces ? $this->contractBrief($replaces) : ['hidden' => true]) : null;
        $replacedBy = $m->visibleReplacedBy($viewer)->all();
        $data['replaced_by'] = array_map([$this, 'contractBrief'], $replacedBy);
        $data['replaced_by_hidden'] = max(0, (int)$m->getReplacedBy()->count() - count($replacedBy));

        // The services under the contract: only those the employee sees, and how many he does not.
        if (CmsDeal::hasContractColumn()) {
            $total = (int)$m->getDeals()->count();
            $visible = $m->getDeals()->forManager(\Yii::$app->user->identity)->orderBy([CmsDeal::tableName().'.id' => SORT_DESC]);
            $visibleCount = (int)(clone $visible)->count();
            $data['deals'] = array_map(static function (CmsDeal $deal) {
                return [
                    'id' => (int)$deal->id, 'name' => (string)$deal->name, 'cms_deal_type_id' => (int)$deal->cms_deal_type_id,
                    'is_active' => (int)$deal->is_active, 'start_at' => $deal->start_at, 'end_at' => $deal->end_at,
                    'amount' => $deal->amount, 'currency_code' => $deal->currency_code,
                ];
            }, $visible->limit(100)->all());
            $data['deals_total'] = $total;
            $data['deals_hidden'] = max(0, $total - $visibleCount);
        }

        $service = ContractService::instance();
        $data['can_update'] = $service->can(ContractService::ACTION_UPDATE, $m);
        $data['allowed_actions'] = array_keys(array_filter(static::actions(), static function (string $action) use ($service, $m) {
            return $service->can($action, $m);
        }));

        return $data;
    }

    protected function userReference($user): ?array
    {
        return $user ? ['id' => (int)$user->id, 'display_name' => (string)$user->displayName] : null;
    }
}
