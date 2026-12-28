<?php

namespace skeeks\cms\mcp\tools;

use skeeks\cms\mcp\services\CmsCompanyService;
use skeeks\cms\mcp\services\CmsContractService;
use skeeks\cms\mcp\services\CmsContractorService;
use skeeks\cms\mcp\services\CmsDealService;
use skeeks\cms\mcp\services\CmsLeadService;
use skeeks\cms\mcp\services\CmsProjectService;
use skeeks\cms\mcp\services\CmsSiteContactService;
use skeeks\cms\mcp\services\CmsTaskService;
use skeeks\cms\mcp\services\CmsUserService;
use skeeks\cms\mcp\services\CmsWorkTimeService;
use skeeks\cms\mcp\services\ShopBillService;
use skeeks\cms\mcp\services\ShopCheckService;
use skeeks\cms\mcp\services\ShopDocumentService;
use skeeks\cms\mcp\services\ShopPaymentService;
use yii\base\Component;

class CrmToolProvider extends Component implements McpToolProviderInterface
{
    public $companyServiceConfig = CmsCompanyService::class;
    public $dealServiceConfig = CmsDealService::class;
    public $leadServiceConfig = CmsLeadService::class;
    public $contractServiceConfig = CmsContractService::class;
    public $contractorServiceConfig = CmsContractorService::class;
    public $userServiceConfig = CmsUserService::class;
    public $projectServiceConfig = CmsProjectService::class;
    public $siteContactServiceConfig = CmsSiteContactService::class;
    public $taskServiceConfig = CmsTaskService::class;
    public $workTimeServiceConfig = CmsWorkTimeService::class;
    public $billServiceConfig = ShopBillService::class;
    public $paymentServiceConfig = ShopPaymentService::class;
    public $documentServiceConfig = ShopDocumentService::class;
    public $checkServiceConfig = ShopCheckService::class;

    public function getTools(): array
    {
        $company = \Yii::createObject($this->companyServiceConfig);
        $deal = \Yii::createObject($this->dealServiceConfig);
        $contractor = \Yii::createObject($this->contractorServiceConfig);
        $user = \Yii::createObject($this->userServiceConfig);
        $project = \Yii::createObject($this->projectServiceConfig);
        $site = \Yii::createObject($this->siteContactServiceConfig);
        $task = \Yii::createObject($this->taskServiceConfig);
        $workTime = \Yii::createObject($this->workTimeServiceConfig);

        $tools = [];
        $tools[] = $this->tool('cms_site_info_get', 'Общая информация текущего или выбранного cms_site из admin-cms-site-info: название, логотип, favicon, рабочее время и основной домен. favicon_note есть, только когда по адресу /favicon.ico виден не загруженный значок: покажите его пользователю.', 'cms.site.read', [$site, 'siteInfoGet'], $this->siteSelectorSchema());
        $tools[] = $this->tool('cms_site_update', 'Изменение названия, логотипа, favicon и рабочего времени cms_site. Сначала загрузите изображения и передайте ID файлов.', 'cms.site.write', [$site, 'siteUpdate'], $this->siteUpdateSchema());
        $tools = array_merge($tools, $this->crud('cms_site_phone', 'телефона сайта', 'cms.site_contact', $site, 'phone', null, $this->siteContactSchemas('phone')));
        $tools = array_merge($tools, $this->crud('cms_site_email', 'email сайта', 'cms.site_contact', $site, 'email', null, $this->siteContactSchemas('email')));
        $tools = array_merge($tools, $this->crud('cms_site_address', 'адреса сайта', 'cms.site_contact', $site, 'address', null, $this->siteContactSchemas('address')));
        $tools = array_merge($tools, $this->crud('cms_site_social', 'социальной ссылки сайта', 'cms.site_contact', $site, 'social', null, $this->siteContactSchemas('social')));
        $tools[] = $this->tool('cms_site_social_type_list', 'Справочник допустимых значений social_type для cms_site_social.', 'cms.site_contact.read', [$site, 'socialTypeList'], $this->object());
        $tools = array_merge($tools, $this->crud('cms_site_domain', 'домена сайта', 'cms.site', $site, 'domain', null, $this->siteContactSchemas('domain')));

        $tools = array_merge($tools, $this->crud('cms_company', 'компании', 'cms.company', $company, 'company', 'companyStats', ['list' => $this->companyListSchema(), 'update' => $this->companyUpdateSchema(), 'stats' => $this->companyStatsSchema()]));
        $tools[] = $this->tool('cms_company_duplicate_check', 'Проверка повторов компании и контакта по всей базе: телефон, email, ИНН (сильные совпадения), название и домен сайта или почты (подсказка). Вызывать перед созданием. Можно передать line — строку целиком. Совпадение с клиентом другого сотрудника приходит с visible=false: только название компании и ответственный, без id и контактов — скажите пользователю «клиент уже есть, ответственный …».', 'cms.company.read', [$company, 'duplicateCheck'], $this->object(['line' => ['type' => 'string', 'description' => 'Строка целиком, как вставили из таблицы или сайта: «Ромашка, +7 900 000-00-00, info@romashka.ru» — разбирается на название, телефоны, email, ИНН и сайт.'], 'name' => ['type' => 'string'], 'phone' => ['type' => 'string'], 'email' => ['type' => 'string'], 'inn' => ['type' => 'string'], 'domain' => ['type' => 'string']]));
        $tools[] = $this->tool('cms_lead_duplicate_check', 'Проверка перед новой сделкой (cms_lead, продажа; в интерфейсе «Сделки»): кто клиент (компании, контакты и открытые сделки с теми же телефоном, email, ИНН, названием или доменом — по всей базе, чужие замаскированы) и есть ли у него открытые сделки (open_leads — доступные сотруднику, hidden_open_leads — сколько у других). Та же потребность — продолжать открытую сделку, новая — новая сделка; решает пользователь. Пример: {"phones":["+7 900 000-00-00"],"emails":["a@romashka.ru"],"name":"Ромашка"}.', 'cms.company.read', [$company, 'leadDuplicateCheck'], $this->object(['line' => ['type' => 'string', 'description' => 'Строка целиком, как вставили из таблицы или сайта: «Ромашка, +7 900 000-00-00, info@romashka.ru» — разбирается на название, телефоны, email, ИНН и сайт.'], 'name' => ['type' => 'string'], 'phone' => ['type' => 'string'], 'phones' => ['type' => 'array', 'items' => ['type' => 'string']], 'email' => ['type' => 'string'], 'emails' => ['type' => 'array', 'items' => ['type' => 'string']], 'inn' => ['type' => 'string'], 'domain' => ['type' => 'string']]));
        $tools = array_merge($tools, $this->leadTools());
        $tools[] = $this->tool('cms_company_create_full', 'Атомарное создание cms_company с телефонами, email, адресами, ссылками, категориями и менеджерами. Без manager_ids ответственный — по кампании (cms_comm_campaign_id) или настройкам CRM «Исходящие продажи». Сначала получите cms_company_status_list, cms_company_category_list и cms_worker_list; при неоднозначном выборе или дублях уточните у пользователя. Если у другой компании тот же телефон, email или ИНН, компания создаётся только с allow_duplicate=true и duplicate_reason (причина от пользователя), пара отмечается как возможный дубль; телефон и email отдельно (cms_company_phone_create, cms_company_email_create) — тоже только с duplicate_reason.', 'cms.company.write', [$company, 'companyCreateFull'], $this->companyFullSchema());
        $tools[] = $this->tool('cms_company_category_replace', 'Компактная безопасная замена одной категории компаний на другую с сохранением всех остальных категорий. Принимает до 100 компаний и возвращает только ID компаний и старые/новые ID категорий.', 'cms.company.write', [$company, 'companyCategoryReplace'], $this->companyCategoryReplaceSchema());
        foreach (['phone', 'email', 'address', 'link'] as $kind) { $tools = array_merge($tools, $this->crud('cms_company_'.$kind, $kind.' компании', 'cms.company', $company, $kind)); }
        $tools = array_merge($tools, $this->crud('cms_company_status', 'статуса компании', 'cms.company_reference', $company, 'status'));
        $tools = array_merge($tools, $this->crud('cms_company_category', 'категории компании', 'cms.company_reference', $company, 'category'));

        $tools = array_merge($tools, $this->crud('cms_deal', 'услуги (cms_deal — услуга или обслуживание клиента, в интерфейсе «Услуги»; продажи — это сделки cms_lead)', 'cms.deal', $deal, 'deal', 'dealStats', ['list' => $this->dealListSchema()]));
        $tools = array_merge($tools, $this->contractTools());
        $tools = array_merge($tools, $this->crud('cms_deal_type', 'типа услуги', 'cms.deal_reference', $deal, 'type'));
        $tools = array_merge($tools, $this->crud('cms_contractor', 'контрагента', 'cms.contractor', $contractor, 'contractor'));
        $tools = array_merge($tools, $this->crud('cms_project', 'проекта', 'cms.project', $project, 'project'));

        $tools = array_merge($tools, $this->crud('cms_user', 'пользователя', 'cms.user', $user, 'user'));
        $tools[] = $this->tool('cms_worker_list', 'Список и поиск сотрудников cms_user с is_worker=1. q ищет по username, имени, фамилии, отчеству и компании.', 'cms.user.read', [$user, 'workerList'], $this->workerListSchema());

        $tools = array_merge($tools, $this->crud('cms_task', 'задачи', 'cms.task', $task, 'task', 'taskStats', ['list' => $this->taskListSchema(), 'stats' => $this->taskStatsSchema(), 'create' => $this->taskMutationSchema(), 'update' => $this->taskMutationSchema(['id'])]));
        $tools[] = $this->tool('cms_task_action', 'Действие как в интерфейсе: accept — принять; start — начать/продолжить и автоматически включить рабочее время; pause — остановить задачу; complete — завершить свою работу (готова или на проверку); approve — подтвердить результат автором; reopen — вернуть на доработку; cancel — отменить. Проверки прав, статуса и интервалы выполняются атомарно. Пауза/завершение задачи не выключает рабочий день. Повтор действия не создаёт интервал повторно.', 'cms.task.write', [$task, 'taskAction'], $this->object(['id' => ['type' => 'integer'], 'action' => ['type' => 'string', 'enum' => ['accept', 'start', 'pause', 'complete', 'approve', 'reopen', 'cancel']]], ['id', 'action']));
        $tools[] = $this->tool('cms_task_status_repair', 'Только администратор: восстановить неизвестный статус по последнему корректному значению журнала. Только принята/на паузе и без открытых интервалов; корректные статусы не меняет.', 'cms.task.write', [$task, 'taskRepairStatus'], $this->idSchema());
        $tools[] = $this->tool('cms_task_day_list', 'Задачи исполнителя на определённый день; по умолчанию текущего OAuth-пользователя.', 'cms.task.read', [$task, 'taskDayList'], $this->object(['date' => ['type' => 'string'], 'executor_id' => ['type' => 'integer'], 'limit' => ['type' => 'integer'], 'offset' => ['type' => 'integer']]));
        $tools[] = $this->tool('cms_task_reorder', 'Изменение порядка активных задач исполнителя с пересчётом планового времени.', 'cms.task.write', [$task, 'taskReorder'], $this->object(['executor_id' => ['type' => 'integer'], 'task_ids' => ['type' => 'array', 'items' => ['type' => 'integer']]], ['task_ids']));
        $tools[] = $this->tool('cms_task_schedule_list', 'Интервалы фактического рабочего времени по задачам.', 'cms.worktime.read', [$workTime, 'taskTimeList'], $this->listSchema());
        $tools[] = $this->tool('cms_task_schedule_get', 'Интервал фактического времени по задаче.', 'cms.worktime.read', [$workTime, 'taskTimeGet'], $this->idSchema());
        $tools[] = $this->tool('cms_task_schedule_create', 'Создание интервала работы по задаче от OAuth-пользователя.', 'cms.worktime.write', [$workTime, 'taskTimeCreate'], $this->mutation());
        $tools[] = $this->tool('cms_task_schedule_update', 'Редактирование интервала работы по задаче.', 'cms.worktime.write', [$workTime, 'taskTimeUpdate'], $this->mutation(['id']));
        $tools[] = $this->tool('cms_task_schedule_stats', 'Срезы фактического времени по сотруднику, задаче, проекту или компании.', 'cms.worktime.read', [$workTime, 'taskTimeStats'], $this->statsSchema());
        $tools[] = $this->tool('cms_user_schedule_list', 'Интервалы общего рабочего времени сотрудников.', 'cms.worktime.read', [$workTime, 'userTimeList'], $this->listSchema());
        $tools[] = $this->tool('cms_user_schedule_get', 'Интервал общего рабочего времени сотрудника.', 'cms.worktime.read', [$workTime, 'userTimeGet'], $this->idSchema());
        $tools[] = $this->tool('cms_user_schedule_create', 'Создание интервала рабочего времени от OAuth-пользователя.', 'cms.worktime.write', [$workTime, 'userTimeCreate'], $this->mutation());
        $tools[] = $this->tool('cms_user_schedule_update', 'Редактирование интервала рабочего времени сотрудника.', 'cms.worktime.write', [$workTime, 'userTimeUpdate'], $this->mutation(['id']));
        $tools[] = $this->tool('cms_user_schedule_stats', 'Срезы общего рабочего времени сотрудников.', 'cms.worktime.read', [$workTime, 'userTimeStats'], $this->statsSchema());

        if (class_exists('skeeks\\cms\\shop\\models\\ShopBill')) {
            $bill = \Yii::createObject($this->billServiceConfig);
            $document = \Yii::createObject($this->documentServiceConfig);
            $tools = array_merge($tools, $this->crud('shop_bill', 'счёта', 'cms.finance', $bill, 'bill', 'billStats'));
            $tools = array_merge($tools, $this->crud('shop_bill_item', 'позиции счёта', 'cms.finance', $bill, 'item'));
            $payment = \Yii::createObject($this->paymentServiceConfig);
            $tools = array_merge($tools, $this->crud('shop_payment', 'платежа', 'cms.finance', $payment, 'payment', 'paymentStats', [
                'list' => $this->paymentListSchema(),
                'stats' => $this->paymentStatsSchema(),
            ]));
            if (class_exists('skeeks\\cms\\shop\\payment\\PaymentAllocator') && method_exists($payment, 'paymentAllocate')) {
                $tools[] = $this->tool('shop_payment_allocate',
                    'Разнести платёж по счетам суммами. mode=auto — сначала старые неоплаченные счета клиента в валюте платежа, не хватило — последний оплачен частично, остаток входящего платежа — аванс клиента; mode=manual — amounts {shop_bill_id: сумма} задаёт всю разноску платежа (счёт не из списка или с 0 отвязывается). Без confirm — предпросмотр, ничего не сохраняется; с confirm=true и idempotency_key — запись, повтор с тем же ключом ничего не меняет. Счёт становится оплаченным, когда оплаты по нему хватает на всю сумму.',
                    'cms.finance.write', [$payment, 'paymentAllocate'],
                    $this->object([
                        'id' => ['type' => 'integer', 'description' => 'ID платежа.'],
                        'mode' => ['type' => 'string', 'enum' => ['auto', 'manual']],
                        'amounts' => ['type' => 'object', 'additionalProperties' => ['type' => ['number', 'string']], 'description' => 'Для mode=manual: {shop_bill_id: сумма}.'],
                        'confirm' => ['type' => 'boolean'],
                        'idempotency_key' => ['type' => 'string', 'description' => 'Обязателен при confirm=true; новый на каждую новую разноску.'],
                    ], ['id']));
            }
            $tools = array_merge($tools, $this->crud('shop_document', 'документа', 'cms.finance', $document, 'document', 'documentStats'));
            $tools = array_merge($tools, $this->crud('shop_document_item', 'позиции документа', 'cms.finance', $document, 'item'));
            $tools = array_merge($tools, $this->crud('shop_check', 'чека', 'cms.finance', \Yii::createObject($this->checkServiceConfig), 'check', 'checkStats'));
        }
        return $tools;
    }

    const DEAL_CONTRACT_HINT = ' cms_contract_id — договор, по которому оказывается услуга (cms_contract): основной договор того же клиента из cms_contract_list с available_for_deal_id; null снимает связь. В ответе contract_set — договор указан; если договор вам недоступен, вместо cms_contract_id приходит contract_hidden=true.';

    /**
     * Contracts of the CRM (skeeks/cms Д1, «Договоры»): a contract of a company or a person client, its
     * appendices and agreements. A different thing from a service (cms_deal) and a deal (cms_lead).
     * The same rights and rules as the screen (CmsContractQuery::forManager(), ContractService); an older
     * core without contracts gets no tools. No delete, no file upload, no dated system actions.
     */
    protected function contractTools(): array
    {
        if (!class_exists('skeeks\\cms\\models\\CmsContract') || !class_exists('skeeks\\cms\\contract\\ContractActionForm')) {
            return [];
        }
        $contract = \Yii::createObject($this->contractServiceConfig);
        $about = 'Договор CRM (cms_contract, в интерфейсе «Договоры») — договор с компанией или клиентом, его приложения и соглашения; это не услуга (cms_deal) и не сделка (cms_lead). ';
        $day = ['type' => ['string', 'integer', 'null'], 'description' => 'День: «2026-12-10» или unix-время.'];
        $fields = [
            'cms_company_id' => ['type' => ['integer', 'null'], 'description' => 'Компания — сторона договора. Указывается либо компания, либо cms_user_id.'],
            'cms_user_id' => ['type' => ['integer', 'null'], 'description' => 'Клиент-человек — сторона договора, если компании нет.'],
            'cms_contract_type_id' => ['type' => 'integer', 'description' => 'Вид договора из cms_contract_type_list; задаёт срок и продление нового договора.'],
            'our_contractor_id' => ['type' => ['integer', 'null'], 'description' => 'Наш контрагент (cms_contractor с is_our=1); по умолчанию — как в последнем договоре.'],
            'contractor_id' => ['type' => ['integer', 'null'], 'description' => 'Контрагент стороны — только из реквизитов этой компании или клиента.'],
            'replaces_contract_id' => ['type' => ['integer', 'null'], 'description' => 'Какой договор этой же стороны заменяет.'],
            'worker_id' => ['type' => ['integer', 'null'], 'description' => 'Ответственный сотрудник (cms_worker_list); по умолчанию — вы.'],
            'number' => ['type' => ['string', 'null'], 'description' => 'Номер, вводится вручную; повтор номера — предупреждение в warnings, не отказ.'],
            'contract_date' => ['type' => ['string', 'null'], 'description' => 'Дата договора, «2026-12-10».'],
            'subject' => ['type' => ['string', 'null']],
            'comment' => ['type' => ['string', 'null']],
            'start_at' => $day,
            'end_at' => ['type' => ['string', 'integer', 'null'], 'description' => 'Последний день срока, «2026-12-10»; null — бессрочный.'],
            'is_auto_prolong' => ['type' => ['boolean', 'integer']],
            'prolong_months' => ['type' => ['integer', 'null']],
            'notice_days' => ['type' => ['integer', 'null'], 'description' => 'За сколько дней до окончания срока заявляется отказ от продления.'],
            'remind_days' => ['type' => ['integer', 'null'], 'description' => 'За сколько дней до срока отказа напомнить.'],
            'parent_start_at' => ['type' => ['string', 'integer', 'null'], 'description' => 'Только для доп. соглашения: новое начало действия основного договора.'],
            'parent_end_at' => ['type' => ['string', 'integer', 'null'], 'description' => 'Только для доп. соглашения: новый последний день основного договора.'],
        ];
        $notWritten = ' Отметки отправки, подписей, отказа и расторжения ставятся только через cms_contract_action; файлы прикрепляются в разделе «Договоры», через API они только читаются.';

        return [
            $this->tool('cms_contract_type_list', 'Виды договоров сайта (справочник): название и значения по умолчанию нового договора — срок, автопродление, дни отказа и напоминания.', 'cms.deal_reference.read', [$contract, 'typeList'], $this->object([
                'include_inactive' => ['type' => 'boolean', 'description' => 'Показать и выключенные виды.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'offset' => ['type' => 'integer', 'minimum' => 0],
            ])),
            $this->tool('cms_contract_list', $about.'Список договоров, доступных вам: клиент виден целиком либо договор ваш (вы автор или ответственный). По умолчанию только основные договоры; приложения и соглашения — с with_children=true или по parent_id. state — состояние, как его видит человек (по статусу и датам). Пример: {"cms_company_id":15,"state":"active","sign_state":"both"}.', 'cms.deal.read', [$contract, 'contractList'], $this->object([
                'q' => ['type' => 'string', 'description' => 'Номер, название или ИНН стороны.'],
                'cms_company_id' => ['type' => 'integer'],
                'cms_user_id' => ['type' => 'integer', 'description' => 'Клиент-человек — сторона договора.'],
                'cms_contract_type_id' => ['type' => ['integer', 'array'], 'items' => ['type' => 'integer']],
                'state' => ['type' => 'string', 'enum' => ['draft', 'pending', 'active', 'refusal', 'expired', 'replaced', 'terminated'], 'description' => 'draft — черновик; pending — ожидает вступления в силу; active — действует; refusal — заявлен отказ (договор действует до даты прекращения включительно); expired — истёк; replaced — заменён другим договором (с дня начала нового); terminated — расторгнут.'],
                'sign_state' => ['type' => 'string', 'enum' => ['none', 'our', 'party', 'both'], 'description' => 'none — не подписан; our — только нами; party — только контрагентом; both — обеими сторонами.'],
                'control' => ['type' => 'string', 'enum' => ['sent_unsigned', 'no_party_sign', 'no_our_copy', 'refusal_soon', 'no_file'], 'description' => 'Списки для разбора: отправлены и не подписаны; нет подписи контрагента; нет нашего экземпляра (подписан, а файла нет); срок отказа от продления близко; no_file — отмечен отправленным или подписанным без файла самого договора.'],
                'send_method' => ['type' => 'string', 'enum' => ['email', 'edo', 'paper']],
                'end_from' => ['type' => ['string', 'integer'], 'description' => 'Срок окончания (последний день) не раньше этого дня.'],
                'end_to' => ['type' => ['string', 'integer'], 'description' => 'Срок окончания не позже этого дня.'],
                'without_term' => ['type' => 'boolean', 'description' => 'Только бессрочные.'],
                'date_from' => ['type' => ['string', 'integer'], 'description' => 'Дата договора — с.'],
                'date_to' => ['type' => ['string', 'integer'], 'description' => 'Дата договора — по.'],
                'worker_id' => ['type' => 'integer', 'description' => 'Ответственный.'],
                'our_contractor_id' => ['type' => 'integer'],
                'parent_id' => ['type' => 'integer', 'description' => 'Приложения и соглашения этого договора.'],
                'with_children' => ['type' => 'boolean', 'description' => 'Показывать и приложения с соглашениями.'],
                'child_kind' => ['type' => 'string', 'enum' => ['appendix', 'addendum', 'termination']],
                'available_for_deal_id' => ['type' => 'integer', 'description' => 'Договоры, которые можно указать у этой услуги (cms_deal): основные договоры её клиента, чужие черновики не предлагаются.'],
                'sort_by' => ['type' => 'string', 'enum' => ['id', 'created_at', 'contract_date', 'start_at', 'end_at', 'number']],
                'sort_direction' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'offset' => ['type' => 'integer', 'minimum' => 0],
            ])),
            $this->tool('cms_contract_get', $about.'Договор по id: состояние и подписи, стороны (реквизиты — зафиксированные при отправке или подписании, иначе текущие), файлы по ролям (download_url — скачивание из карточки договора в CRM, нужен вход сотрудника), история отправок, приложения и соглашения (недоступные вам связанные договоры не называются: parent_hidden, replaces_hidden, children_hidden, replaced_by_hidden), услуги по договору (deals — доступные вам, deals_hidden — сколько недоступных), allowed_actions — какие действия сейчас возможны. Замена: когда договор, заменяющий этот (replaced_by), становится действующим, этот действует по replaced_end_date (день перед началом нового) и с начала нового имеет state=replaced; пока новый не действует, replaced_end_date пуст и договор действует как прежде. stale=true у файла или отправки — сделано до смены сторон договора: хранится, но подпись не подтверждает (has_sign_proof его не считает).', 'cms.deal.read', [$contract, 'contractGet'], $this->idSchema()),
            $this->tool('cms_contract_create', $about.'Создание договора от текущего OAuth-пользователя. Сначала найдите клиента (cms_company_list) и вид (cms_contract_type_list); без срока в запросе срок и продление берутся из вида. Новый договор — черновик; status=active (старый уже подписанный договор) принимается только с подтверждающим файлом, поэтому вносится в разделе «Договоры». Приложение или соглашение: parent_id и child_kind — сторона и вид берутся из основного договора.'.$notWritten, 'cms.deal.write', [$contract, 'contractCreate'], $this->object($fields + [
                'status' => ['type' => 'string', 'enum' => ['draft', 'active']],
                'parent_id' => ['type' => 'integer', 'description' => 'Основной договор — для приложения или соглашения.'],
                'child_kind' => ['type' => 'string', 'enum' => ['appendix', 'addendum', 'termination'], 'description' => 'appendix — приложение; addendum — доп. соглашение; termination — соглашение о расторжении.'],
                'attributes' => ['type' => 'object'],
            ])),
            $this->tool('cms_contract_update', $about.'Редактирование договора. Расторгнутый договор не редактируется; после первой отправки или подписи стороны и контрагенты зафиксированы.'.$notWritten, 'cms.deal.write', [$contract, 'contractUpdate'], $this->object(['id' => ['type' => 'integer']] + $fields + ['attributes' => ['type' => 'object']], ['id'])),
            $this->tool('cms_contract_action', $about.'Отметка по договору, как кнопки карточки: sent — запись о том, что договор уже отправлен человеком (CRM при этом ничего не отправляет): date, method: email, edo, paper; для ЭДО edo_operator (обязателен) и edo_external_id (номер или ссылка на документ, необязательно); recipient; cms_storage_file_id — какой файл договора отправлен. Любая отметка отправки и любая подпись принимаются, только когда у договора есть файл самого договора — текст, подписанный экземпляр или скан (файл «Другое» не считается); через API файл не прикладывается, его прикрепляет человек в карточке договора, и без файла отметка отклоняется с этим пояснением. Через ЭДО оператор (edo_operator) обязателен всегда; подписанный экземпляр при ЭДО не нужен (он лежит у оператора), номер или ссылка на документ — по желанию; sign_our=true вместе с отправкой через ЭДО отмечает и нашу подпись (одно действие), без него отмечается только отправка. Почтой и на бумаге единственный файл договора берётся сам, из нескольких нужно назвать cms_storage_file_id; signed_our — подписан нами; signed_party — подписан контрагентом; refusal — заявлен отказ (side: our или party; ends_at — до какого дня действует, по умолчанию конец срока); terminate — расторгнуть (reason); reopen — вернуть в работу (только администратор; если затем изменить сторону или реквизиты, прежние подписанные экземпляры и отправки ЭДО подпись не подтверждают — нужен новый экземпляр или новый документ в ЭДО; договор, который он заменил, сам не восстанавливается; отправленный черновик без единой подписи тоже возвращается — его отправки остаются в истории с recalled=true, договор снова считается неотправленным); unreplace — отменить замену: снять с договора отметку «заменён», когда заменивший его договор возвращён в работу или больше на него не ссылается (пока тот действует — отказ). У заменённого договора (state=replaced) refusal и terminate недоступны: он уже не действует; договор, который только заменяется с будущей даты, действует, и они возможны. Без confirm ничего не сохраняется: проверяются правила и возвращается requires_confirmation с описанием последствий — покажите его человеку и повторите с confirm=true. Вторая подпись (договор становится подписанным обеими сторонами и действующим) принимается только с подтверждением: файл «Подписан обеими сторонами» или «Скан» у договора (его прикрепляет человек в разделе «Договоры») либо документ в ЭДО — передайте edo_operator (и, если есть, edo_external_id — номер или ссылку) прямо в signed_our / signed_party, тогда вместе с подписью записывается отправка через ЭДО на дату подписи; уже отмеченная отправка через ЭДО с оператором тоже подходит. Автопродление и прекращение по заявленному отказу выполняет система по датам, удаления нет.', 'cms.deal.write', [$contract, 'contractAction'], $this->object([
                'id' => ['type' => 'integer'],
                'action' => ['type' => 'string', 'enum' => ['sent', 'signed_our', 'signed_party', 'refusal', 'terminate', 'reopen', 'unreplace']],
                'date' => ['type' => ['string', 'integer'], 'description' => 'День действия, «2026-12-10»; по умолчанию сегодня.'],
                'method' => ['type' => 'string', 'enum' => ['email', 'edo', 'paper'], 'description' => 'Способ отправки для sent.'],
                'edo_operator' => ['type' => 'string', 'description' => 'Оператор ЭДО: код общего справочника — diadoc (Контур.Диадок), sbis (СБИС, Saby), astral (Калуга Астрал), taxcom (Такском), 1c-edo (1С-ЭДО) — или название другого оператора. Привычные названия («Диадок», «Контур», «сбис», «saby») сопоставляются с кодом сами. В ответе у отправки — edo_operator_code и edo_operator_name.'],
                'edo_external_id' => ['type' => 'string', 'description' => 'Номер или ссылка на документ у оператора ЭДО (необязательно, до 2000 символов).'],
                'sign_our' => ['type' => 'boolean', 'description' => 'Только для sent с method=edo: вместе с отправкой отметить подпись нашей стороны той же датой (в ЭДО подпись ставится при отправке). По умолчанию false.'],
                'recipient' => ['type' => 'string', 'description' => 'Кому отправлен.'],
                'cms_storage_file_id' => ['type' => 'integer', 'description' => 'Файл этого договора из cms_contract_get.files.'],
                'comment' => ['type' => 'string'],
                'side' => ['type' => 'string', 'enum' => ['our', 'party'], 'description' => 'Кто заявил отказ.'],
                'ends_at' => ['type' => ['string', 'integer'], 'description' => 'Для refusal: последний день действия договора.'],
                'reason' => ['type' => 'string', 'description' => 'Причина расторжения.'],
                'confirm' => ['type' => 'boolean'],
            ], ['id', 'action'])),
        ];
    }

    protected function dealListSchema(): array
    {
        $schema = $this->listSchema();
        foreach (['cms_deal_type_id', 'cms_company_id', 'cms_user_id', 'cms_lead_id'] as $field) {
            $schema['properties'][$field] = ['type' => 'integer'];
        }
        $schema['properties']['is_active'] = ['type' => ['boolean', 'integer']];
        $schema['properties']['overdue'] = ['type' => 'boolean', 'description' => 'Включённые услуги с прошедшим сроком окончания.'];
        $schema['properties']['contract_control'] = ['type' => 'string', 'enum' => ['none', 'active_none', 'ended', 'has'], 'description' => 'По договору услуги: none — без договора; active_none — действующие услуги без договора; ended — действующие услуги, договор которых истёк или расторгнут; has — с договором.'];
        $schema['properties']['cms_contract_id'] = ['type' => 'integer', 'description' => 'Услуги по этому договору (cms_contract); договор должен быть доступен вам.'];
        return $schema;
    }

    /**
     * Deals (П2в): CmsLead — «Сделки», sales in pipelines; cms_deal is a service («Услуги»).
     * The same rights as the screen (forManager, CrmAccess), scopes of the CRM clients.
     */
    protected function leadTools(): array
    {
        $lead = \Yii::createObject($this->leadServiceConfig);
        $about = 'Сделка — продажа (cms_lead, в интерфейсе «Сделки»); услуга — другое (cms_deal, «Услуги»). ';
        $amounts = 'amount — «Сумма», ожидаемая сумма открытой сделки; deal_amount — «Сумма сделки», итог успешной; это разные показатели, складывать их нельзя. ';
        $client = [
            'cms_company_id' => ['type' => 'integer', 'description' => 'Своя компания (видимая вам, из cms_company_list или совпадения visible=true).'],
            'cms_user_id' => ['type' => 'integer', 'description' => 'Свой контакт (человек).'],
            'company_ref' => ['type' => 'string', 'description' => '«Работать с этим клиентом»: ref совпадения visible=false из cms_lead_duplicate_check. Сделка будет на вас с доступом «Свои сделки», основной ответственный получит уведомление; при by_approval=true уйдёт запрос, сделка — после одобрения.'],
            'client_ref' => ['type' => 'string', 'description' => 'То же для контакта (человека).'],
            'client_line' => ['type' => 'string', 'description' => 'Новый клиент строкой целиком: «Ромашка, Иван, +7 900 000-00-00, info@romashka.ru, romashka.ru» — название, контакт, телефоны, email, сайт.'],
            'company_name' => ['type' => 'string', 'description' => 'Новая компания.'],
            'company_phones' => ['type' => 'array', 'items' => ['type' => 'string']],
            'company_emails' => ['type' => 'array', 'items' => ['type' => 'string']],
            'company_site' => ['type' => 'string'],
            'inn' => ['type' => 'string', 'description' => 'ИНН — только для проверки повторов.'],
            'client_first_name' => ['type' => 'string', 'description' => 'Новый контакт (человек).'],
            'client_last_name' => ['type' => 'string'],
            'client_phone' => ['type' => 'string', 'description' => 'Телефон нового контакта (вместе с client_first_name). К сделке телефоны не добавляются: контакты живут в компании или человеке.'],
            'client_email' => ['type' => 'string', 'description' => 'Email нового контакта (вместе с client_first_name).'],
            'duplicate_of_ref' => ['type' => 'string', 'description' => '«Это другая компания»: ref похожей записи из совпадения; вместе с duplicate_reason.'],
            'duplicate_reason' => ['type' => 'string', 'description' => 'Почему это другая компания (в строгом режиме «Повторы клиентов» обязательно).'],
            'comment' => ['type' => 'string', 'description' => 'Комментарий основному ответственному при «Работать с этим клиентом».'],
            'confirm' => ['type' => 'boolean', 'description' => 'true — пользователь подтвердил новую сделку, хотя у клиента есть открытые.'],
        ];

        return [
            $this->tool('cms_lead_list', $about.'Список сделок, доступных вам (как в разделе «Сделки»). '.$amounts.'Пример: {"status":["open"],"mine":true}.', 'cms.company.read', [$lead, 'leadList'], $this->object([
                'q' => ['type' => 'string', 'description' => 'Название или номер сделки.'],
                'status' => ['type' => ['string', 'array'], 'items' => ['type' => 'string'], 'description' => 'unsorted — «Неразобранное»; in_work — в работе; open — оба; success — успешные; rejected — отказ; triaged — закрытые разбором (объединены, поддержка, спам).'],
                'pipeline_id' => ['type' => 'integer', 'description' => 'Воронка из cms_lead_stage_list.'],
                'stage_id' => ['type' => 'integer'],
                'executor_id' => ['type' => 'integer', 'description' => 'Ответственный (cms_worker_list).'],
                'mine' => ['type' => 'boolean', 'description' => 'Только где вы ответственный.'],
                'cms_company_id' => ['type' => 'integer'],
                'cms_user_id' => ['type' => 'integer'],
                'source_type' => ['type' => 'string', 'description' => 'Источник (канал): manual, visit (визит в салон / офис), form, email, phone, api, mailing и др.'],
                'referral_id' => ['type' => ['integer', 'string'], 'description' => '«Откуда узнали»: id из cms_lead_referral_list; none — сделки без него.'],
                'date_field' => ['type' => 'string', 'enum' => ['created_at', 'processed_at', 'updated_at'], 'description' => 'К какой дате относится date_from/date_to; processed_at — дата закрытия.'],
                'date_from' => ['type' => ['string', 'integer']],
                'date_to' => ['type' => ['string', 'integer']],
                'sort_by' => ['type' => 'string', 'enum' => ['id', 'created_at', 'updated_at', 'processed_at', 'amount', 'deal_amount']],
                'sort_direction' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'offset' => ['type' => 'integer', 'minimum' => 0],
            ])),
            $this->tool('cms_lead_get', $about.'Карточка сделки: клиент (чужая компания — только название и ответственный), контакты «Из обращения», суммы, воронка и этап, история этапов, задачи, что вам можно (can), обзор (последний контакт, КП, сотрудничество) и последние события. '.$amounts, 'cms.company.read', [$lead, 'leadGet'], $this->object([
                'id' => ['type' => 'integer'],
                'events_limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Сколько последних событий ленты вернуть (10). Полная лента — cms_crm_history_get.'],
            ], ['id'])),
            $this->tool('cms_lead_stage_list', 'Воронки сделок (cms_lead) и их этапы: id для cms_lead_list, cms_lead_create и cms_lead_move.', 'cms.company.read', [$lead, 'stageList'], $this->object()),
            $this->tool('cms_lead_referral_list', '«Откуда узнали»: список сайта (Яндекс Директ, Поиск, 2ГИС, Рекомендация…) с правилами автозаполнения. id и code — для referral_id / referral_code в cms_lead_create, cms_lead_update и фильтра cms_lead_list.', 'cms.company.read', [$lead, 'referralList'], $this->object([
                'include_inactive' => ['type' => 'boolean', 'description' => 'Показать и выключенные пункты (они остаются у старых сделок).'],
            ])),
            $this->tool('cms_lead_reject_reason_list', 'Причины отказа по сделкам (cms_lead) для cms_lead_close с result=rejected.', 'cms.company.read', [$lead, 'rejectReasonList'], $this->object()),
            $this->tool('cms_lead_create', $about.'Новая сделка с клиентом, как окно «Новая сделка». Клиент обязателен: свой по id; чужой — company_ref/client_ref («Работать с этим клиентом»); новый — client_line или поля; телефоны и email пишутся в компанию или человека, у сделки своих нет. '
                .'Перед новым клиентом сервер сам проверяет повторы по всей базе: при совпадении ответ requires_confirmation с вариантами (чужие данные не раскрываются: «клиент уже есть, ответственный …»); при открытых сделках клиента — повторите с confirm=true, если потребность новая. '
                .'Повтор события не создаёт вторую сделку: передайте source_type + source_ref (заявка, письмо, звонок) или idempotency_key — второй вызов вернёт первую сделку (repeated=true). Название необязательно. '.$amounts, 'cms.company.write', [$lead, 'leadCreate'], $this->object($client + [
                'name' => ['type' => 'string', 'description' => 'Необязательно: иначе «Компания — источник» или «Сделка №…».'],
                'description' => ['type' => 'string'],
                'amount' => ['type' => 'number', 'description' => '«Сумма» — ожидаемая.'],
                'executor_id' => ['type' => 'integer', 'description' => 'Ответственный; по умолчанию — ответственный клиента или вы.'],
                'pipeline_id' => ['type' => 'integer'],
                'stage_id' => ['type' => 'integer'],
                'source_type' => ['type' => 'string', 'description' => 'По умолчанию api; visit — клиент пришёл в салон или офис.'],
                'referral_id' => ['type' => 'integer', 'description' => '«Откуда узнали» (cms_lead_referral_list). Не передан — заполнится сам по правилам, если получится.'],
                'referral_code' => ['type' => 'string', 'description' => 'Или код пункта «Откуда узнали», например yandex_direct.'],
                'source_ref' => ['type' => 'string', 'description' => 'Ключ события у источника (id заявки, звонка, письма), не длиннее 190.'],
                'source_name' => ['type' => 'string'],
                'source_url' => ['type' => 'string'],
                'idempotency_key' => ['type' => 'string', 'description' => 'Ключ повтора вызова, если у события нет своего source_ref; один и тот же ключ возвращает ту же сделку.'],
            ])),
            $this->tool('cms_lead_update', $about.'Изменить название, описание, «Сумму» (amount), «Откуда узнали» (referral_id) открытой сделки или сменить ответственного (executor_id, как «Сменить ответственного»: может ответственный, его руководитель, ответственный клиента, администратор). Этап — cms_lead_move, итог — cms_lead_close.', 'cms.company.write', [$lead, 'leadUpdate'], $this->object([
                'id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'amount' => ['type' => ['number', 'null'], 'description' => '«Сумма» — ожидаемая.'],
                'referral_id' => ['type' => ['integer', 'null'], 'description' => '«Откуда узнали» (cms_lead_referral_list); null — очистить.'],
                'referral_code' => ['type' => 'string', 'description' => 'Или код пункта «Откуда узнали».'],
                'executor_id' => ['type' => 'integer'],
                'comment' => ['type' => 'string', 'description' => 'Комментарий к смене ответственного.'],
            ], ['id'])),
            $this->tool('cms_lead_move', $about.'Перенести открытую сделку на этап (stage_id) или в другую воронку (pipeline_id, этап необязателен) — как на канбане; переход записывается в историю. Неразобранную сначала разберите (cms_lead_triage), закрытую — cms_lead_close result=reopen.', 'cms.company.write', [$lead, 'leadMove'], $this->object([
                'id' => ['type' => 'integer'],
                'stage_id' => ['type' => 'integer'],
                'pipeline_id' => ['type' => 'integer'],
            ], ['id'])),
            $this->tool('cms_lead_close', $about.'Завершить сделку в работе: success — с обязательной deal_amount («Сумма сделки», о чём договорились) и result_comment; rejected — с reject_reason_id (cms_lead_reject_reason_list) или reject_reason текстом; reopen — вернуть закрытую в работу. Успех сам ничего не создаёт: заказ и услугу оформляет человек. '.$amounts, 'cms.company.write', [$lead, 'leadClose'], $this->object([
                'id' => ['type' => 'integer'],
                'result' => ['type' => 'string', 'enum' => ['success', 'rejected', 'reopen']],
                'deal_amount' => ['type' => 'number'],
                'result_comment' => ['type' => 'string', 'description' => 'Результат обработки (обязателен при успехе).'],
                'partner_reward_value' => ['type' => 'number', 'description' => 'Вознаграждение партнёру — обязательно при успехе сделки партнёра.'],
                'reject_reason_id' => ['type' => 'integer'],
                'reject_reason' => ['type' => 'string'],
            ], ['id', 'result'])),
            $this->tool('cms_lead_triage', $about.'Разобрать сделку из «Неразобранного»: accept — взять в работу (клиент как в cms_lead_create, stage_id); merge — это продолжение открытой сделки target_lead_id (контакты и задачи переходят туда); support — обращение по услуге: задача по cms_deal_id или без услуги; spam — закрыть как спам. Перед accept найдите клиента: cms_lead_duplicate_check.', 'cms.company.write', [$lead, 'leadTriage'], $this->object($client + [
                'id' => ['type' => 'integer'],
                'action' => ['type' => 'string', 'enum' => ['accept', 'merge', 'support', 'spam']],
                'stage_id' => ['type' => 'integer'],
                'executor_id' => ['type' => 'integer'],
                'target_lead_id' => ['type' => 'integer'],
                'cms_deal_id' => ['type' => 'integer', 'description' => 'Услуга клиента (cms_deal) для support.'],
            ], ['id', 'action'])),
        ];
    }

    protected function paymentListSchema(): array
    {
        $schema = $this->listSchema();
        $schema['properties']['available_for_user_id'] = [
            'type' => 'integer',
            'minimum' => 1,
            'description' => 'Платежи, доступные сотруднику через его компании и клиентов (включая подчинённых). Сначала найдите сотрудника через cms_worker_list. Только администратор может выбрать другого сотрудника; права OAuth-пользователя сохраняются.',
        ];
        foreach (['cms_site_id', 'cms_company_id', 'cms_user_id'] as $field) {
            $schema['properties'][$field] = ['type' => 'integer'];
        }
        $schema['properties']['currency_code'] = ['type' => 'string'];
        $schema['properties']['date_from']['description'] = 'Начало диапазона created_at.';
        $schema['properties']['date_to']['description'] = 'Конец диапазона created_at (для даты включительно до конца дня).';
        return $schema;
    }

    protected function paymentStatsSchema(): array
    {
        $schema = $this->paymentListSchema();
        foreach (['sort_by', 'sort_direction', 'limit', 'offset', 'named_filters'] as $field) {
            unset($schema['properties'][$field]);
        }
        $schema['properties']['group_by'] = ['type' => 'string', 'enum' => ['company', 'user', 'site', 'currency']];
        return $schema;
    }

    protected function crud(string $prefix, string $label, string $scope, $service, string $methodPrefix, string $statsMethod = null, array $schemas = []): array
    {
        $createDescription = 'Создание '.$label.' от текущего OAuth-пользователя.';
        if ($prefix === 'cms_company') { $createDescription .= ' Возможные дубли возвращаются для подтверждения пользователя.'; }
        if ($prefix === 'cms_deal') { $createDescription .= ' Перед созданием получите cms_deal_type_list и уточните неоднозначный тип.'.self::DEAL_CONTRACT_HINT; }
        if ($prefix === 'cms_task') { $createDescription .= ' Статус определяется сервером; для начала работы используйте cms_task_action. Перед созданием разрешите компанию, проект и исполнителя через соответствующие list-инструменты; неоднозначный выбор уточните у пользователя.'; }
        $updateDescription = 'Редактирование '.$label.'. Автор системных полей не принимается из MCP.';
        if ($prefix === 'cms_task') { $updateDescription .= ' Поле status недоступно для записи; используйте cms_task_action.'; }
        if ($prefix === 'cms_deal') { $updateDescription .= self::DEAL_CONTRACT_HINT; }
        if ($prefix === 'cms_company') { $updateDescription .= ' category_ids и manager_ids полностью заменяют соответствующие связи; пустой массив очищает их.'; }
        if ($prefix === 'cms_company_phone' || $prefix === 'cms_company_email') {
            $createDescription .= ' Если такой контакт уже есть у другой компании, сохранение отклоняется с ответом «уже есть, ответственный …»; добавить его можно только с duplicate_reason — почему это другая компания (запись отмечается как возможный повтор).';
            $updateDescription .= ' cms_company_id менять нельзя: контакт не переносится в другую компанию. Смена значения проверяется на повторы так же, как создание (duplicate_reason).';
        }
        $result = [
            $this->tool($prefix.'_list', 'Список, поиск и фильтрация '.$label.'.', $scope.'.read', [$service, $methodPrefix.'List'], $schemas['list'] ?? $this->listSchema()),
            $this->tool($prefix.'_get', 'Получение '.$label.' по id.'.($prefix === 'cms_task' ? ' results содержит число результатов задачи (закреплённых комментариев) и последние из них; добавить результат — cms_task_comment_create с is_result=true.' : ''), $scope.'.read', [$service, $methodPrefix.'Get'], $schemas['get'] ?? $this->idSchema()),
            $this->tool($prefix.'_create', $createDescription, $scope.'.write', [$service, $methodPrefix.'Create'], $schemas['create'] ?? $this->mutation()),
            $this->tool($prefix.'_update', $updateDescription, $scope.'.write', [$service, $methodPrefix.'Update'], $schemas['update'] ?? $this->mutation(['id'])),
        ];
        if ($statsMethod) { $result[] = $this->tool($prefix.'_stats', 'Агрегированные статистические срезы для '.$label.'.', $scope.'.read', [$service, $statsMethod], $schemas['stats'] ?? $this->statsSchema()); }
        return $result;
    }

    protected function tool(string $name, string $description, string $scope, $callback, array $schema): CallbackTool { return new CallbackTool(['name' => $name, 'description' => $description, 'requiredScope' => $scope, 'callback' => $callback, 'inputSchema' => $schema]); }
    protected function object(array $properties = [], array $required = []): array { $s = ['type' => 'object', 'properties' => $properties, 'additionalProperties' => true]; if ($required) { $s['required'] = $required; } return $s; }
    protected function idSchema(): array { return $this->object(['id' => ['type' => 'integer']], ['id']); }
    protected function listSchema(): array { return $this->object(['q' => ['type' => 'string'], 'filters' => ['type' => 'object'], 'named_filters' => ['type' => 'array', 'items' => ['type' => 'string']], 'date_from' => ['type' => ['string', 'integer']], 'date_to' => ['type' => ['string', 'integer']], 'sort_by' => ['type' => 'string'], 'sort_direction' => ['type' => 'string', 'enum' => ['asc', 'desc']], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'offset' => ['type' => 'integer', 'minimum' => 0]]); }
    protected function workerListSchema(): array { return $this->object(['q' => ['type' => 'string', 'description' => 'Поиск по username, имени, фамилии, отчеству и компании.'], 'id' => ['type' => 'integer'], 'is_active' => ['type' => ['boolean', 'integer']], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'offset' => ['type' => 'integer', 'minimum' => 0]]); }
    protected function companyListSchema(): array { return $this->object(['q' => ['type' => 'string', 'description' => 'Поиск компании. Для быстрого поиска только по названию передайте search_scope=name.'], 'search_scope' => ['type' => 'string', 'enum' => ['name', 'all'], 'description' => 'name — только название; all — название, описание, контакты, адреса, ссылки, контрагенты и пользователи.'], 'id' => ['type' => ['integer', 'array'], 'items' => ['type' => 'integer']], 'cms_company_status_id' => ['type' => ['integer', 'array'], 'items' => ['type' => 'integer']], 'company_type' => ['type' => ['string', 'array'], 'items' => ['type' => 'string']], 'cms_company_category_id' => ['type' => ['integer', 'array'], 'items' => ['type' => 'integer'], 'description' => 'ID категории из cms_company_category_list.'], 'manager_id' => ['type' => ['integer', 'array'], 'items' => ['type' => 'integer'], 'description' => 'ID ответственного сотрудника из cms_worker_list.'], 'created_by' => ['type' => ['integer', 'array'], 'items' => ['type' => 'integer'], 'description' => 'ID OAuth-пользователя, создавшего компанию.'], 'named_filters' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['has_overdue_deals', 'has_tasks', 'has_tasks_for_me', 'has_unpaid_bills', 'has_overdue_bills']]], 'date_from' => ['type' => ['string', 'integer'], 'description' => 'Начало диапазона created_at.'], 'date_to' => ['type' => ['string', 'integer'], 'description' => 'Конец диапазона created_at.'], 'sort_by' => ['type' => 'string', 'enum' => ['id', 'created_at', 'name', 'status', 'type']], 'sort_direction' => ['type' => 'string', 'enum' => ['asc', 'desc']], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'offset' => ['type' => 'integer', 'minimum' => 0]]); }
    protected function companyUpdateSchema(): array { return $this->object(['id' => ['type' => 'integer'], 'attributes' => ['type' => 'object', 'description' => 'Те же изменяемые поля можно передать вложенным объектом.'], 'name' => ['type' => 'string'], 'description' => ['type' => 'string'], 'company_type' => ['type' => 'string'], 'cms_company_status_id' => ['type' => 'integer'], 'cms_image_id' => ['type' => ['integer', 'null']], 'category_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Полностью заменяет категории компании; пустой массив очищает категории.'], 'manager_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Полностью заменяет ответственных сотрудников; пустой массив очищает связи.']], ['id']); }
    protected function companyCategoryReplaceSchema(): array { return $this->object(['company_id' => ['type' => 'integer', 'description' => 'ID одной компании.'], 'company_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1, 'maxItems' => 100, 'description' => 'ID компаний, доступных текущему OAuth-пользователю.'], 'from_category_id' => ['type' => 'integer'], 'to_category_id' => ['type' => 'integer']], ['from_category_id', 'to_category_id']); }
    protected function companyStatsSchema(): array { $schema = $this->companyListSchema(); unset($schema['properties']['sort_by'], $schema['properties']['sort_direction'], $schema['properties']['limit'], $schema['properties']['offset']); $schema['properties']['group_by'] = ['type' => 'string', 'enum' => ['status', 'type']]; return $schema; }
    protected function taskMutationSchema(array $required = []): array
    {
        $schema = $this->mutation($required);
        unset($schema['properties']['status']);
        $schema['properties']['cms_deal_id'] = ['type' => ['integer', 'null'], 'minimum' => 1, 'description' => 'ID услуги (cms_deal), к которой относится задача. Услуга должна быть доступна текущему пользователю и принадлежать тому же клиенту.'];
        $schema['properties']['cms_lead_id'] = ['type' => 'integer', 'description' => 'ID сделки (продажи, cms_lead; в интерфейсе «Сделки»): задача по работе со сделкой (перезвонить, уточнить). Сделка должна быть доступна текущему пользователю.'];
        $schema['properties']['attributes']['description'] = 'Поля задачи, кроме status. Статус меняется только через cms_task_action.';
        $schema['properties']['plan_start_at'] = ['type' => ['string', 'integer', 'null'], 'description' => 'Начало задачи (unix-время или дата-время сайта). Указанное время закрепляет задачу: система её не сдвигает. Без начала (или null) задача «авто»: её ставят в ближайшее свободное время рабочего графика исполнителя после его очереди.'];
        $schema['properties']['reminder'] = ['type' => 'string', 'enum' => ['', '0', '300', '900', '1800', '3600', '86400', 'custom'], 'description' => 'Напоминание: пусто — нет; число — за столько секунд до начала (0 — в начале), переезжает вместе с началом; custom — в своё время remind_at. Приходит исполнителю важным уведомлением (CRM, MAX, Telegram, почта — по его настройкам).'];
        $schema['properties']['remind_at'] = ['type' => ['string', 'integer', 'null'], 'description' => 'Время напоминания при reminder=custom (unix-время или дата-время сайта), не в прошлом.'];
        $schema['properties']['deadline_at'] = ['type' => ['string', 'integer', 'null'], 'description' => 'Крайний срок (необязательно, unix-время или дата-время сайта). Если расчётный конец задачи позже, в ответе behind_deadline=true и пометка «не успевает» в интерфейсе; уведомлений нет.'];
        $schema['properties']['remind_author'] = ['type' => 'boolean', 'description' => 'Напомнить и автору задачи.'];
        $schema['properties']['is_fixed_start'] = ['type' => 'boolean', 'description' => 'Булавка без нового начала: true — закрепить на текущем начале, false — снять закрепление (система сама поставит задачу в свободное время, время может сразу измениться). В истории задачи запись с автором.'];
        $schema['properties']['start_mode'] = ['type' => 'string', 'enum' => ['auto', 'day', 'fixed'], 'description' => 'auto — по графику, начало рассчитает система; day — на день: фиксирован только день (plan_start_at=Y-m-d или plan_day), время внутри дня ставит система; fixed — закрепить на plan_start_at с временем (по умолчанию, если plan_start_at передан с временем). Плановые задачи по проектам (статьи, этапы SEO) ставьте на день.'];
        $schema['properties']['plan_day'] = ['type' => 'string', 'description' => 'День задачи «на день», Y-m-d: время внутри дня поставит система. То же, что plan_start_at без времени.'];
        return $schema;
    }
    private function taskStatusFilter(): array
    {
        $labels = [];
        foreach (\skeeks\cms\models\CmsTask::statuses() as $code => $label) {
            $labels[] = $code . ' — ' . $label;
        }
        return ['type' => ['string', 'integer', 'array'], 'description' => 'Статус задачи: ' . implode(', ', $labels) . '.'];
    }
    protected function taskListSchema(): array { return $this->object(['q' => ['type' => 'string', 'description' => 'Поиск только по названию и описанию задачи. Для автора используйте created_by.'], 'status' => $this->taskStatusFilter(), 'executor_id' => ['type' => 'integer'], 'created_by' => ['type' => 'integer', 'description' => 'ID автора задачи из cms_user/cms_worker_list.'], 'updated_by' => ['type' => 'integer'], 'cms_project_id' => ['type' => 'integer'], 'cms_deal_id' => ['type' => 'integer'], 'cms_company_id' => ['type' => 'integer'], 'cms_user_id' => ['type' => 'integer'], 'cms_lead_id' => ['type' => 'integer', 'description' => 'ID сделки (продажи, cms_lead), с которой связана задача.'], 'parent_cms_task_id' => ['type' => 'integer'], 'named_filters' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['mine', 'active', 'overdue']]], 'date_from' => ['type' => ['string', 'integer'], 'description' => 'Начало диапазона plan_start_at.'], 'date_to' => ['type' => ['string', 'integer'], 'description' => 'Конец диапазона plan_start_at.'], 'sort_by' => ['type' => 'string', 'enum' => ['id', 'created_at', 'plan_start_at', 'plan_end_at', 'executor_sort', 'status']], 'sort_direction' => ['type' => 'string', 'enum' => ['asc', 'desc']], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'offset' => ['type' => 'integer', 'minimum' => 0]]); }
    protected function taskStatsSchema(): array { return $this->object(['group_by' => ['type' => 'string', 'enum' => ['status', 'executor', 'project', 'company']], 'metric' => ['type' => 'string', 'enum' => ['count', 'plan_duration', 'fact_duration']], 'status' => $this->taskStatusFilter(), 'executor_id' => ['type' => 'integer'], 'created_by' => ['type' => 'integer'], 'updated_by' => ['type' => 'integer'], 'cms_project_id' => ['type' => 'integer'], 'cms_deal_id' => ['type' => 'integer'], 'cms_company_id' => ['type' => 'integer'], 'cms_user_id' => ['type' => 'integer'], 'named_filters' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['mine', 'active', 'overdue']]], 'date_from' => ['type' => ['string', 'integer'], 'description' => 'Начало диапазона created_at.'], 'date_to' => ['type' => ['string', 'integer'], 'description' => 'Конец диапазона created_at.']]); }
    protected function siteSelectorSchema(): array { return $this->object(['id' => ['type' => 'integer', 'description' => 'ID cms_site; по умолчанию текущий сайт.'], 'cms_site_id' => ['type' => 'integer', 'description' => 'Альтернативное имя ID cms_site.']]); }
    protected function siteUpdateSchema(): array { return $this->object(['id' => ['type' => 'integer', 'description' => 'ID cms_site; по умолчанию текущий сайт.'], 'cms_site_id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'image_id' => ['type' => ['integer', 'null'], 'description' => 'ID загруженного логотипа из cms_storage_file_upload.'], 'favicon_storage_file_id' => ['type' => ['integer', 'null'], 'description' => 'ID загруженного favicon из cms_storage_file_upload.'], 'work_time' => ['type' => ['object', 'array', 'string', 'null']], 'attributes' => ['type' => 'object']]); }
    protected function siteContactSchemas(string $kind): array
    {
        $list = ['cms_site_id' => ['type' => 'integer', 'description' => 'По умолчанию текущий сайт.'], 'id' => ['type' => ['integer', 'array'], 'items' => ['type' => 'integer']], 'q' => ['type' => 'string'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'offset' => ['type' => 'integer', 'minimum' => 0]];
        $properties = ['id' => ['type' => 'integer'], 'cms_site_id' => ['type' => 'integer', 'description' => 'По умолчанию текущий сайт.'], 'attributes' => ['type' => 'object']];
        $required = [];
        $shown = ['type' => ['boolean', 'integer'], 'description' => 'Показывать на сайте. false скрывает запись от посетителей везде: в шапке, подвале, контактах, блоках и микроразметке. Удаления нет: ненужное скрывают.'];
        if ($kind === 'phone' || $kind === 'email') {
            $properties += ['value' => ['type' => 'string'], 'name' => ['type' => ['string', 'null']], 'priority' => ['type' => 'integer'], 'is_active' => $shown];
            $list['is_active'] = ['type' => ['boolean', 'integer']];
            $required = ['value'];
        } elseif ($kind === 'address') {
            $properties += ['value' => ['type' => 'string'], 'name' => ['type' => ['string', 'null']], 'latitude' => ['type' => ['number', 'null'], 'description' => 'Точка на карте, вместе с longitude. Не знаете точно — не указывайте: адрес будет на сайте, а на карте его не будет.'], 'longitude' => ['type' => ['number', 'null']], 'work_time' => ['type' => ['object', 'array', 'string', 'null']], 'cms_image_id' => ['type' => ['integer', 'null']], 'priority' => ['type' => 'integer'], 'is_active' => $shown];
            $list['is_active'] = ['type' => ['boolean', 'integer']];
            $required = ['value'];
        } elseif ($kind === 'social') {
            $properties += ['social_type' => ['type' => 'string', 'description' => 'Получите допустимые значения через cms_site_social_type_list.'], 'url' => ['type' => 'string'], 'name' => ['type' => ['string', 'null']], 'priority' => ['type' => 'integer'], 'is_active' => $shown];
            $list['is_active'] = ['type' => ['boolean', 'integer']];
            $list['social_type'] = ['type' => ['string', 'array'], 'items' => ['type' => 'string']];
            $required = ['social_type', 'url'];
        } elseif ($kind === 'domain') {
            $properties += ['domain' => ['type' => 'string', 'description' => 'Имя хоста без схемы и пути.'], 'is_main' => ['type' => ['boolean', 'integer'], 'description' => 'Установка нового основного домена снимает флаг с предыдущего.'], 'is_https' => ['type' => ['boolean', 'integer']]];
            $list += ['domain' => ['type' => 'string'], 'is_main' => ['type' => ['boolean', 'integer']], 'is_https' => ['type' => ['boolean', 'integer']]];
            $required = ['domain'];
        }
        return [
            'list' => $this->object($list),
            'get' => $this->object(['id' => ['type' => 'integer'], 'cms_site_id' => ['type' => 'integer']], ['id']),
            'create' => $this->object($properties, $required),
            'update' => $this->object($properties, ['id']),
        ];
    }
    protected function mutation(array $required = []): array { return $this->object(['id' => ['type' => 'integer'], 'attributes' => ['type' => 'object'], 'name' => ['type' => 'string'], 'description' => ['type' => 'string'], 'cms_site_id' => ['type' => 'integer'], 'cms_company_id' => ['type' => 'integer'], 'cms_user_id' => ['type' => 'integer'], 'cms_project_id' => ['type' => 'integer'], 'cms_lead_id' => ['type' => ['integer', 'null'], 'description' => 'ID сделки (продажи, cms_lead; в интерфейсе «Сделки»), по которой сделана запись: услуга, счёт, документ. Сделка должна быть доступна текущему пользователю и относиться к тому же клиенту; на уровнях «Свои сделки» и «Свои сделки и данные компании» новая запись клиента — только по своей открытой сделке.'], 'executor_id' => ['type' => 'integer'], 'status' => ['type' => ['string', 'integer']], 'date_from' => ['type' => ['string', 'integer']], 'date_to' => ['type' => ['string', 'integer']], 'shop_bill_id' => ['type' => 'integer'], 'shop_document_id' => ['type' => 'integer'], 'shop_product_id' => ['type' => 'integer'], 'source_shop_bill_id' => ['type' => 'integer'], 'source_shop_bill_item_id' => ['type' => 'integer'], 'measure_name' => ['type' => 'string'], 'quantity' => ['type' => 'number'], 'price' => ['type' => 'number'], 'discount_amount' => ['type' => 'number'], 'discount_value' => ['type' => 'string'], 'discount_name' => ['type' => 'string'], 'currency_code' => ['type' => 'string'], 'vat_name' => ['type' => 'string'], 'sort' => ['type' => 'integer'], 'items' => ['type' => 'array', 'items' => ['type' => 'object']]], $required); }
    protected function statsSchema(): array { return $this->object(['group_by' => ['type' => 'string'], 'metric' => ['type' => 'string'], 'filters' => ['type' => 'object'], 'named_filters' => ['type' => 'array', 'items' => ['type' => 'string']], 'date_from' => ['type' => ['string', 'integer']], 'date_to' => ['type' => ['string', 'integer']]]); }
    protected function companyFullSchema(): array { return $this->object(['name' => ['type' => 'string'], 'description' => ['type' => 'string'], 'cms_company_status_id' => ['type' => 'integer'], 'category_ids' => ['type' => 'array', 'items' => ['type' => 'integer']], 'manager_ids' => ['type' => 'array', 'items' => ['type' => 'integer']], 'phones' => ['type' => 'array', 'items' => ['type' => 'object']], 'emails' => ['type' => 'array', 'items' => ['type' => 'object']], 'addresses' => ['type' => 'array', 'items' => ['type' => 'object']], 'links' => ['type' => 'array', 'items' => ['type' => 'object']], 'cms_comm_campaign_id' => ['type' => 'integer', 'description' => 'Кампания потока (бот, рассылка): ответственный новой компании — по её настройке «Ответственный за новые компании». Без кампании и без manager_ids — по настройкам CRM «Исходящие продажи» (по умолчанию — вы); без ответственного компания не создаётся.'], 'allow_duplicate' => ['type' => 'boolean'], 'duplicate_reason' => ['type' => 'string', 'description' => 'Почему это другая компания: обязательно, если совпал телефон, email или ИНН другой компании.']], ['name']); }
}
