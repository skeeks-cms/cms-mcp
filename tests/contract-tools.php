<?php
// Contracts of the CRM through REST/MCP (skeeks/cms Д1, step Д1-4): cms_contract_type_list, cms_contract_list,
// cms_contract_get, cms_contract_create, cms_contract_update, cms_contract_action and the contract of a service
// in cms_deal_*.
// - the catalogue: schemas, scopes, no delete and no dated system actions; a token without the write scope;
// - the screen's path: create/update through the validated model, marks only through the action with a dry run
//   without confirm; «подпись обеих сторон только с подтверждением» with the text of the interface;
// - access by levels: what the tools show equals CmsContractQuery::forManager() of the employee;
// - a service: cms_contract_id read and written through the model, a contract the employee does not see is
//   neither named nor accepted, the list filters, the services of a contract with the number of hidden ones.
// CONTRACT_TOOLS_TEST=local php tests/contract-tools.php — a local site only, every group in a transaction that
// is rolled back. Identities: TEST_ADMIN_ID (1), TEST_DEAL_USER_ID (1663, an ordinary employee).
if (getenv('CONTRACT_TOOLS_TEST') !== 'local') {
    throw new RuntimeException('Set CONTRACT_TOOLS_TEST=local.');
}
define('ROOT_DIR', getenv('TEST_APP_ROOT') ?: '/app');
define('YII_ENV', 'dev');
define('YII_DEBUG', true);
require ROOT_DIR.'/vendor/skeeks/cms/bootstrap.php';
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-'.ENV, 'params', 'params-web-'.ENV)], 'params-web-'.ENV);
$c = $config->get($config->has('web-'.ENV) ? 'web-'.ENV : 'web');
$c['components']['request']['scriptFile'] = ROOT_DIR.'/frontend/web/index.php';
$c['components']['request']['scriptUrl'] = '/index.php';
$c['components']['request']['hostInfo'] = getenv('TEST_HOST_INFO') ?: 'http://localhost';
$c['components']['user']['enableSession'] = false;
new yii\web\Application($c);
Yii::$app->errorHandler->unregister();

use skeeks\cms\crm\CrmAccess;
use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractor;
use skeeks\cms\models\CmsContractSend;
use skeeks\cms\models\CmsContractType;
use skeeks\cms\models\CmsCrmAccessRequest;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsDealType;
use skeeks\cms\models\CmsUser;
use skeeks\cms\oauth2\models\CmsOauthAccessToken;
use yii\db\Query;

$checks = 0;
$verbose = (bool)getenv('VERBOSE');
function check($ok, $message) { global $checks, $verbose; if (!$ok) { throw new RuntimeException($message); } ++$checks; if ($verbose) { echo "  ok  $message\n"; } }
function run(string $tool, array $arguments = [], bool $readOnly = false) {
    $scopes = array_values(Yii::$app->oauth2Server->resources['cms-rest-api']['scopes']);
    if ($readOnly) {
        $scopes = array_values(array_filter($scopes, static fn($s) => substr((string)$s, -6) !== '.write'));
    }
    return Yii::$app->cmsMcp->executeTool($tool, $arguments, new CmsOauthAccessToken(['scopes' => json_encode($scopes)]), ['transport' => 'test']);
}
/**
 * The message of a refusal; fails when the call went through — and when it broke instead of
 * refusing. A refusal is what the services and the access layer throw for the caller: exactly
 * yii\base\Exception or a UserException (ContractException, an HTTP 403). An error of PHP or of
 * the database (a TypeError, yii\db\Exception — a subclass of yii\base\Exception) is a failure.
 */
function refused(string $tool, array $arguments, string $what, bool $readOnly = false): string {
    try {
        run($tool, $arguments, $readOnly);
    } catch (Throwable $e) {
        if (get_class($e) !== \yii\base\Exception::class && !$e instanceof \yii\base\UserException) {
            throw new RuntimeException('Not a refusal but '.get_class($e).': '.$what.' — '.$e->getMessage(), 0, $e);
        }
        ++$GLOBALS['checks'];
        if ($GLOBALS['verbose']) { echo "  ok  $what — ".$e->getMessage()."\n"; }
        return $e->getMessage();
    }
    throw new RuntimeException('Must be refused: '.$what);
}
function actAs($user) { Yii::$app->user->setIdentity($user); CrmAccess::instance()->resetMemo(); }
function row(int $id): array { return (new Query())->from(CmsContract::tableName())->where(['id' => $id])->one() ?: []; }
function ids(array $page): array { $ids = array_map(static fn($item) => (int)$item['id'], $page['items']); sort($ids); return $ids; }
function text($value): string { return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }

Yii::$app->skeeks->site = \skeeks\cms\models\CmsSite::find()->default()->one();
$siteId = (int)Yii::$app->skeeks->site->id;
$admin = CmsUser::findOne((int)(getenv('TEST_ADMIN_ID') ?: 1));
$worker = CmsUser::findOne((int)(getenv('TEST_DEAL_USER_ID') ?: 1663));
check($admin && $worker && !Yii::$app->authManager->checkAccess((int)$worker->id, skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS),
    'The administrator and a plain employee exist');
check(CmsContract::ready() && CmsDeal::hasContractColumn(), 'The contract tables and cms_deal.cms_contract_id exist');
$access = CrmAccess::instance();
$db = Yii::$app->db;
$type = CmsContractType::find()->cmsSite()->andWhere(['is_active' => 1])->orderBy(['sort' => SORT_ASC, 'name' => SORT_ASC])->one();
check((bool)$type, 'The site has a kind of contracts');
$dealTypeId = (int)CmsDealType::find()->select('id')->orderBy(['id' => SORT_ASC])->scalar();
$today = CmsContract::today();
$dayText = static fn(int $day) => (new DateTimeImmutable('@'.$day))->setTimezone(CmsContract::dayTimeZone())->format('Y-m-d');

/** A company whose main responsible is the administrator; the employee gets $level (null — no link). */
$company = function (string $name, ?string $level) use ($access, $admin, $worker) {
    actAs($admin);
    $model = new CmsCompany(['name' => 'Проверка договоров API: '.$name.' '.substr(md5(microtime(true).mt_rand()), 0, 6)]);
    $model->save(false);
    $access->setMain(CmsCrmAccessRequest::RECORD_COMPANY, (int)$model->id, (int)$admin->id);
    if ($level !== null) {
        $access->grantLink(CmsCrmAccessRequest::RECORD_COMPANY, (int)$model->id, (int)$worker->id, $level);
    }
    $access->resetMemo();
    return $model;
};
$partyContractor = function (CmsCompany $owner) use ($siteId, $db) {
    $model = new CmsContractor(['cms_site_id' => $siteId, 'contractor_type' => CmsContractor::TYPE_LEGAL, 'name' => 'ООО «Проверка договоров API»',
        'full_name' => 'Общество с ограниченной ответственностью «Проверка договоров API»', 'inn' => (string)random_int(1000000000, 9999999999)]);
    $model->save(false);
    $db->createCommand()->insert('{{%cms_company2contractor}}', ['cms_company_id' => (int)$owner->id, 'cms_contractor_id' => (int)$model->id])->execute();
    return $model;
};
/** A contract as the service saves it (an active one has no file here: the tests of access are not about the proof). */
$contract = function (array $attributes) use ($type, $admin) {
    actAs($admin);
    $status = $attributes['status'] ?? CmsContract::STATUS_DRAFT;
    unset($attributes['status']);
    $model = new CmsContract();
    $model->setAttributes($attributes + ['cms_contract_type_id' => (int)$type->id], false);
    if (!$model->validate()) {
        throw new RuntimeException('contract fixture: '.text($model->errors));
    }
    $model->status = $status;
    $model->allowTransition(\skeeks\cms\contract\ContractService::instance())->save(false);
    return CmsContract::findOne((int)$model->id);
};
$service = function (CmsCompany $owner, CmsUser $author, string $name) use ($dealTypeId) {
    actAs($author);
    $model = new CmsDeal(['name' => 'Проверка договоров API: '.$name, 'cms_company_id' => (int)$owner->id, 'cms_deal_type_id' => $dealTypeId, 'start_at' => time(),
        'description' => '', 'is_auto' => 0, 'amount' => 0, 'currency_code' => 'RUB', 'is_periodic' => 0, 'is_active' => 1]);
    $model->save(false);
    CmsDeal::updateAll(['created_by' => (int)$author->id], ['id' => (int)$model->id]);
    return CmsDeal::findOne((int)$model->id);
};
$group = function (string $title, callable $body) use ($db, $verbose) {
    if ($verbose) { echo "== $title\n"; }
    $tx = $db->beginTransaction();
    try {
        $body();
    } finally {
        $tx->rollBack();
        Yii::$app->user->setIdentity(null);
        CrmAccess::instance()->resetMemo();
    }
};

try {
    // ------------------------------------------------------------------ the catalogue
    $group('catalogue', function () use ($admin) {
        actAs($admin);
        $tools = Yii::$app->cmsMcp->getTools();
        $scopes = ['cms_contract_type_list' => 'cms.deal_reference.read', 'cms_contract_list' => 'cms.deal.read', 'cms_contract_get' => 'cms.deal.read',
            'cms_contract_create' => 'cms.deal.write', 'cms_contract_update' => 'cms.deal.write', 'cms_contract_action' => 'cms.deal.write'];
        $registered = Yii::$app->oauth2Server->resources['cms-rest-api']['scopes'];
        foreach ($scopes as $name => $scope) {
            check(isset($tools[$name]) && $tools[$name]->getRequiredScope() === $scope && in_array($scope, $registered, true), "$name is registered with the scope $scope");
            check(($tools[$name]->getInputSchema()['type'] ?? '') === 'object', "$name has an object schema");
        }
        $contractTools = array_values(array_filter(array_keys($tools), static fn($name) => strpos($name, 'cms_contract_') === 0));
        sort($contractTools);
        $expected = array_keys($scopes);
        sort($expected);
        check($contractTools === $expected, 'No other cms_contract_* tools (no delete, no prolongation): '.implode(', ', $contractTools));
        $actions = $tools['cms_contract_action']->getInputSchema()['properties']['action']['enum'];
        check($actions === ['sent', 'signed_our', 'signed_party', 'refusal', 'terminate', 'reopen', 'unreplace'], 'The actions are the buttons of the card only');
        check($actions === array_keys(\skeeks\cms\mcp\services\CmsContractService::actions()), 'and the schema lists the actions of the service');
        check($tools['cms_contract_action']->getInputSchema()['required'] === ['id', 'action'], 'The action needs id and action');
        $list = $tools['cms_contract_list']->getInputSchema()['properties'];
        foreach (['cms_company_id', 'cms_user_id', 'cms_contract_type_id', 'state', 'sign_state', 'control', 'end_from', 'end_to', 'parent_id', 'available_for_deal_id'] as $filter) {
            check(isset($list[$filter]), "cms_contract_list has the filter $filter");
        }
        $same = static function (array $left, array $right) { sort($left); sort($right); return $left === $right; };
        check($same($list['state']['enum'], array_keys(CmsContract::states())) && $same($list['sign_state']['enum'], array_keys(CmsContract::signStates()))
            && $same($list['control']['enum'], array_keys(\skeeks\cms\models\queries\CmsContractQuery::controls())), 'The filter values are those of the model');
        $dealList = $tools['cms_deal_list']->getInputSchema()['properties'];
        check($same($dealList['contract_control']['enum'], array_keys(\skeeks\cms\models\queries\CmsDealQuery::contractControls())) && isset($dealList['cms_contract_id']),
            'cms_deal_list has contract_control and cms_contract_id');
        foreach (['status', 'signed_our_at', 'sent_at', 'terminated_at'] as $field) {
            check(!isset($tools['cms_contract_update']->getInputSchema()['properties'][$field]), "cms_contract_update does not offer $field");
        }
        $types = run('cms_contract_type_list');
        check($types['total'] >= 1 && isset($types['items'][0]['name'], $types['items'][0]['id']), 'cms_contract_type_list returns the kinds');
        check(ids($types) == array_map('intval', (function () { $ids = CmsContractType::find()->cmsSite()->andWhere(['is_active' => 1])->select('id')->column(); sort($ids); return $ids; })()),
            'Only active kinds of the site by default');
    });

    // ------------------------------------------------------- create, update, actions (the administrator)
    $group('create, update and actions', function () use ($admin, $company, $partyContractor, $type, $today, $dayText) {
        $A = $company('действия', null);
        $party = $partyContractor($A);
        actAs($admin);
        $number = 'API-'.substr(md5(microtime(true)), 0, 8);

        $before = (int)CmsContract::find()->count();
        refused('cms_contract_create', ['cms_company_id' => (int)$A->id, 'cms_contract_type_id' => (int)$type->id, 'number' => $number], 'A token without the write scope creates nothing', true);
        $message = refused('cms_contract_create', ['cms_company_id' => (int)$A->id, 'cms_contract_type_id' => (int)$type->id, 'number' => $number, 'status' => 'active'],
            'A contract entered as active at once needs a confirmation');
        check(mb_strpos($message, CmsContract::SIGN_PROOF_ERROR) !== false, 'with the text of the interface');
        refused('cms_contract_create', ['cms_company_id' => (int)$A->id, 'cms_contract_type_id' => (int)$type->id, 'signed_our_at' => $today], 'A mark is not written by create');
        refused('cms_contract_create', ['cms_company_id' => (int)$A->id, 'cms_contract_type_id' => (int)$type->id, 'status' => 'terminated'], 'An unknown status of a new contract');
        refused('cms_contract_create', ['cms_contract_type_id' => (int)$type->id], 'A contract without a side');
        check((int)CmsContract::find()->count() === $before, 'Refused calls created nothing');

        $created = run('cms_contract_create', ['cms_company_id' => (int)$A->id, 'cms_contract_type_id' => (int)$type->id, 'contractor_id' => (int)$party->id,
            'number' => $number, 'subject' => 'Проверка договоров API', 'start_at' => $dayText($today)]);
        $id = (int)$created['id'];
        $reference = new CmsContract(['cms_contract_type_id' => (int)$type->id, 'start_at' => $today]);
        $reference->applyTypeDefaults();
        $stored = row($id);
        check($stored['status'] === CmsContract::STATUS_DRAFT && $created['state'] === CmsContract::STATE_DRAFT && $created['sign_state'] === CmsContract::SIGN_NONE, 'A new contract is a draft');
        check((int)$stored['created_by'] === (int)$admin->id && (int)$stored['worker_id'] === (int)$admin->id, 'The author and the responsible are the OAuth user');
        check((int)$stored['start_at'] === $today && (string)$stored['end_at'] === (string)$reference->end_at && (int)$stored['is_auto_prolong'] === (int)$reference->is_auto_prolong,
            'The term and the prolongation come from the kind, as in the form');
        check($created['company']['id'] === (int)$A->id && $created['type']['id'] === (int)$type->id && $created['start_date'] === $dayText($today), 'The answer names the side, the kind and the days');
        check($created['files'] === [] && $created['sends'] === [] && $created['children'] === [] && $created['deals'] === [] && $created['deals_hidden'] === 0, 'An empty contract has no files, sendings, children, services');
        check(in_array('sent', $created['allowed_actions'], true) && !in_array('refusal', $created['allowed_actions'], true), 'allowed_actions follow ContractService::can()');

        $again = run('cms_contract_create', ['cms_company_id' => (int)$A->id, 'cms_contract_type_id' => (int)$type->id, 'number' => $number]);
        check(!empty($again['warnings']), 'A repeated number is a warning, not a refusal');

        // Update: the form's fields only.
        $updated = run('cms_contract_update', ['id' => $id, 'attributes' => ['subject' => 'Изменённый предмет'], 'end_at' => $dayText($today + 400 * CmsContract::DAY)]);
        check($updated['subject'] === 'Изменённый предмет' && $updated['end_date'] === $dayText($today + 400 * CmsContract::DAY), 'cms_contract_update changes the subject and the term');
        refused('cms_contract_update', ['id' => $id, 'status' => 'active'], 'The status is not changed by update');
        refused('cms_contract_update', ['id' => $id, 'attributes' => ['signed_party_at' => $today]], 'A mark is not changed by update, in attributes too');
        refused('cms_contract_update', ['id' => $id, 'subject' => 'x'], 'A token without the write scope changes nothing', true);
        refused('cms_contract_update', ['id' => $id, 'end_at' => $dayText($today - 10 * CmsContract::DAY)], 'The end before the start is refused by the model');
        // Д1-5 (review 28): only a real calendar day or a unix time is a date.
        foreach (['2027-02-30' => 'the 30th of February', 'tomorrow' => 'a relative word', '+1 year' => 'a relative expression', '10.12.2027' => 'another format', '2027-13-01' => 'the 13th month'] as $bad => $what) {
            refused('cms_contract_update', ['id' => $id, 'end_at' => $bad], 'A date: '.$what);
        }
        check($dayText((int)row($id)['end_at']) === $dayText($today + 400 * CmsContract::DAY), 'and the term is not changed by them');
        $byUnix = run('cms_contract_update', ['id' => $id, 'end_at' => $today + 400 * CmsContract::DAY + 3600]);
        check($byUnix['end_date'] === $dayText($today + 400 * CmsContract::DAY), 'A unix time is the midnight of its day');
        check(row($id)['status'] === CmsContract::STATUS_DRAFT && row($id)['signed_party_at'] === null && row($id)['subject'] === 'Изменённый предмет', 'Refused updates changed nothing');

        // The API attaches no files: a person does it in the card. The tests attach the text of a contract as he would.
        $session = Yii::$app->session;
        ini_set('session.use_cookies', '0');
        if (!$session->isActive) { $session->setId(bin2hex(random_bytes(16))); $session->open(); }
        $project = static fn(string $name) => \skeeks\cms\services\TemporaryUploads::putBytes('%PDF-1.4 contract api test', $name)['token'];
        $attachText = static fn(int $contractId): int => (int)CmsContract::findOne($contractId)->attachFiles([$project('text-'.$contractId.'.docx')], \skeeks\cms\models\CmsContractFile::ROLE_DRAFT)[0]->storage_file_id;
        // Actions: a dry run first.
        refused('cms_contract_action', ['id' => $id, 'action' => 'prolong', 'confirm' => true], 'The dated system actions are not exposed');
        refused('cms_contract_action', ['id' => $id, 'action' => 'sent', 'confirm' => true], 'A token without the write scope marks nothing', true);
        // The contract itself must be in the CRM before any sending and any signature (step Д1-15, owner's remark
        // 12.12.2026) — through ЭДО too; the API attaches no file, a person does it in the card.
        foreach ([false, true] as $confirm) {
            foreach (['email' => CmsContract::SENT_FILE_ERROR, 'paper' => CmsContract::SENT_FILE_ERROR, 'edo' => CmsContract::SENT_EDO_ERROR] as $method => $text) {
                $message = refused('cms_contract_action', ['id' => $id, 'action' => 'sent', 'method' => $method, 'edo_external_id' => 'DOC-0', 'confirm' => $confirm],
                    'sent without a file of the contract (ЭДО: without the operator): '.$method.($confirm ? '' : ' (dry run)'));
                check(mb_strpos($message, $text) !== false, 'with the text of the interface');
            }
        }
        foreach ([['action' => 'sent', 'method' => 'edo', 'edo_operator' => 'Диадок', 'edo_external_id' => 'DOC-0'],
                     ['action' => 'sent', 'method' => 'edo', 'edo_operator' => 'Диадок', 'sign_our' => true],
                     ['action' => 'signed_our'], ['action' => 'signed_party'], ['action' => 'signed_party', 'edo_operator' => 'diadoc']] as $mark) {
            foreach ([false, true] as $confirm) {
                $message = refused('cms_contract_action', ['id' => $id, 'confirm' => $confirm] + $mark,
                    'Д1-15: '.$mark['action'].' without a file of the contract'.(isset($mark['method']) ? ' (ЭДО with the operator)' : '').($confirm ? '' : ' (dry run)'));
                check(mb_strpos($message, CmsContract::CONTRACT_FILE_ERROR) !== false && mb_strpos($message, 'в карточке договора') !== false,
                    'with the text of the interface, and the answer says where the file is attached');
            }
        }
        check(row($id)['sent_at'] === null && row($id)['signed_our_at'] === null && row($id)['snapshot_at'] === null && !CmsContractSend::find()->andWhere(['cms_contract_id' => $id])->exists(), 'and nothing is written');
        // The requisites of the sides (step Д1-8): the only ones are put by the model, without them nothing is sent or signed.
        $auto = run('cms_contract_create', ['cms_company_id' => (int)$A->id, 'cms_contract_type_id' => (int)$type->id, 'number' => $number.'-АВТО']);
        check((int)row((int)$auto['id'])['contractor_id'] === (int)$party->id && (int)row((int)$auto['id'])['our_contractor_id'] > 0, 'create without contractor_id takes the only requisites of the side and our default ones');
        $bareCompany = $company('без реквизитов', null);
        $bare = (int)run('cms_contract_create', ['cms_company_id' => (int)$bareCompany->id, 'cms_contract_type_id' => (int)$type->id, 'number' => $number.'-БЕЗ'])['id'];
        check(row($bare)['contractor_id'] === null && row($bare)['status'] === CmsContract::STATUS_DRAFT, 'A side without requisites: the draft is created');
        foreach ([['action' => 'sent', 'method' => 'edo', 'edo_operator' => 'Диадок', 'edo_external_id' => 'B-1'], ['action' => 'signed_our'], ['action' => 'signed_party']] as $mark) {
            foreach ([false, true] as $confirm) {
                $message = refused('cms_contract_action', ['id' => $bare, 'confirm' => $confirm] + $mark, $mark['action'].' without the requisites of the side'.($confirm ? '' : ' (dry run)'));
                check(mb_strpos($message, CmsContract::REQUISITES_PARTY_ERROR) !== false, 'with the text of the interface');
            }
        }
        check(row($bare)['sent_at'] === null && row($bare)['signed_our_at'] === null && row($bare)['signed_party_at'] === null && row($bare)['snapshot_at'] === null
            && !CmsContractSend::find()->andWhere(['cms_contract_id' => $bare])->exists(), 'and nothing is written');

        // «Подписан нами при отправке» (step Д1-8): only on request and only through ЭДО.
        $edoSend = ['action' => 'sent', 'method' => 'edo', 'edo_operator' => 'Диадок', 'edo_external_id' => 'ONE-1'];
        $oneStep = (int)run('cms_contract_create', ['cms_company_id' => (int)$A->id, 'cms_contract_type_id' => (int)$type->id, 'contractor_id' => (int)$party->id, 'number' => $number.'-ЭДО'])['id'];
        $attachText($oneStep);
        $plain = run('cms_contract_action', ['id' => $oneStep, 'confirm' => true] + $edoSend);
        check($plain['sign_state'] === CmsContract::SIGN_NONE && row($oneStep)['signed_our_at'] === null && (int)row($oneStep)['sent_at'] === $today,
            'sent through ЭДО without sign_our marks only the sending (the default is off)');
        // The operator (step Д1-9): a free text is matched to the common list, a code is taken as it is; the answer has both.
        check($plain['sends'][0]['edo_operator'] === 'diadoc' && $plain['sends'][0]['edo_operator_code'] === 'diadoc' && $plain['sends'][0]['edo_operator_name'] === 'Контур.Диадок',
            'edo_operator «Диадок» is stored as the code diadoc; the answer gives the code and the name');
        $byCode = run('cms_contract_action', ['id' => $oneStep, 'action' => 'sent', 'method' => 'edo', 'edo_operator' => 'taxcom', 'edo_external_id' => 'ONE-T', 'confirm' => true]);
        $unknown = run('cms_contract_action', ['id' => $oneStep, 'action' => 'sent', 'method' => 'edo', 'edo_operator' => 'Синердокс', 'edo_external_id' => 'ONE-S', 'confirm' => true]);
        $operators = array_column($unknown['sends'], 'edo_operator_name', 'edo_external_id');
        $codes = array_column($unknown['sends'], 'edo_operator_code', 'edo_external_id');
        check(($operators['ONE-T'] ?? null) === 'Такском' && ($codes['ONE-T'] ?? null) === 'taxcom' && ($operators['ONE-S'] ?? null) === 'Синердокс' && ($codes['ONE-S'] ?? null) === 'other',
            'A code is accepted; an operator outside the list is «other» with its name');
        $message = refused('cms_contract_action', ['id' => $oneStep, 'action' => 'sent', 'method' => 'edo', 'edo_operator' => 'other', 'edo_external_id' => 'ONE-O', 'confirm' => true],
            'The word «other» without a name is no operator');
        check(mb_strpos($message, CmsContract::SENT_EDO_ERROR) !== false, 'with the text of the interface');
        foreach (['email', 'paper'] as $method) {
            $message = refused('cms_contract_action', ['id' => $oneStep, 'action' => 'sent', 'method' => $method, 'sign_our' => true, 'confirm' => true], 'sign_our with the method '.$method);
            check(mb_strpos($message, CmsContract::SIGN_WITH_SEND_ERROR) !== false, 'with the text of the interface');
        }
        refused('cms_contract_action', ['id' => $oneStep, 'action' => 'signed_party', 'sign_our' => true, 'confirm' => true], 'sign_our belongs to sent only');
        $preview = run('cms_contract_action', ['id' => $oneStep, 'edo_external_id' => 'ONE-2', 'sign_our' => true] + $edoSend);
        check(!empty($preview['requires_confirmation']) && mb_strpos($preview['message'], 'подпись нашей стороны') !== false && row($oneStep)['signed_our_at'] === null
            && count(run('cms_contract_get', ['id' => $oneStep])['sends']) === 3, 'The dry run of sent with sign_our tells both marks and writes nothing');
        $signed = run('cms_contract_action', ['id' => $oneStep, 'edo_external_id' => 'ONE-2', 'sign_our' => true, 'confirm' => true] + $edoSend);
        check($signed['sign_state'] === CmsContract::SIGN_OUR && (int)row($oneStep)['signed_our_at'] === $today && count($signed['sends']) === 4 && array_column($signed['files'], 'role') === [\skeeks\cms\models\CmsContractFile::ROLE_DRAFT]
            && $signed['state'] === CmsContract::STATE_DRAFT, 'sent with sign_our: the sending and our signature, no signed file — only the text of the contract');
        $again = run('cms_contract_action', ['id' => $oneStep, 'edo_external_id' => 'ONE-3', 'sign_our' => true, 'confirm' => true] + $edoSend);
        check(count($again['sends']) === 5 && $again['sign_state'] === CmsContract::SIGN_OUR, 'A contract we have signed already just gets the sending');

        $projectFile = (int)CmsContract::findOne($id)->attachFiles([$project('project.pdf')], \skeeks\cms\models\CmsContractFile::ROLE_DRAFT)[0]->storage_file_id;
        $preview = run('cms_contract_action', ['id' => $id, 'action' => 'sent', 'method' => 'email', 'recipient' => 'client@example.test']);
        check(!empty($preview['requires_confirmation']) && mb_strpos($preview['message'], 'письмо не отправляет') !== false && row($id)['sent_at'] === null
            && !CmsContractSend::find()->andWhere(['cms_contract_id' => $id])->exists(), 'Without confirm nothing is saved; the preview says that no letter is sent');
        $sent = run('cms_contract_action', ['id' => $id, 'action' => 'sent', 'method' => 'email', 'recipient' => 'client@example.test', 'confirm' => true]);
        check($sent['applied'] === 'sent' && (int)row($id)['sent_at'] === $today && count($sent['sends']) === 1 && $sent['sends'][0]['method'] === 'email'
            && row($id)['snapshot_at'] !== null, 'sent: a row of the history, the summary and the snapshot of the requisites');
        check((int)CmsContractSend::find()->andWhere(['cms_contract_id' => $id])->one()->storage_file_id === $projectFile, 'the only file of the contract is the sent one');
        check(!empty($sent['party_requisites']['is_snapshot']) || $sent['party_requisites'] !== [], 'The requisites of the side are returned');
        // After the first sending the contractors are fixed: an update that tries to empty them leaves them as they were.
        $kept = run('cms_contract_update', ['id' => $id, 'contractor_id' => null, 'cms_company_id' => (int)$A->id + 0, 'our_contractor_id' => 0]);
        check((int)row($id)['contractor_id'] === (int)$party->id && (int)row($id)['our_contractor_id'] > 0 && !empty($kept['party_requisites']['is_snapshot']),
            'After the first sending the contractors cannot be emptied');
        $foreignParty = $partyContractor($company('чужие реквизиты', null));
        refused('cms_contract_update', ['id' => $id, 'contractor_id' => (int)$foreignParty->id], 'and cannot be changed');

        refused('cms_contract_action', ['id' => $id, 'action' => 'refusal', 'side' => 'our', 'confirm' => true], 'A refusal only for an active contract');
        $our = run('cms_contract_action', ['id' => $id, 'action' => 'signed_our', 'date' => $dayText($today), 'confirm' => true]);
        check($our['sign_state'] === CmsContract::SIGN_OUR && $our['state'] === CmsContract::STATE_DRAFT, 'signed_our: the first signature needs no file');
        refused('cms_contract_action', ['id' => $id, 'action' => 'signed_our', 'confirm' => true], 'The same signature twice');

        // «Подпись обеих сторон только с подтверждением»: the dry run and the real call say the text of the interface.
        foreach ([false, true] as $confirm) {
            $message = refused('cms_contract_action', ['id' => $id, 'action' => 'signed_party', 'confirm' => $confirm], 'The second signature without a confirmation'.($confirm ? '' : ' (dry run)'));
            check(mb_strpos($message, CmsContract::SIGN_PROOF_WINDOW_ERROR) !== false, 'with the short text of the window');
        }
        $message = refused('cms_contract_action', ['id' => $id, 'action' => 'signed_party', 'edo_external_id' => 'DOC-'.$id, 'confirm' => true], 'The second signature confirmed by ЭДО without the operator');
        check(mb_strpos($message, CmsContract::SIGN_PROOF_EDO_ERROR) !== false, 'with the text of the interface');
        check(row($id)['signed_party_at'] === null && row($id)['status'] === CmsContract::STATUS_DRAFT, 'and the contract stays a draft signed by us');

        // The ЭДО document named in the signature itself is the confirmation: the sending is recorded with the signature.
        $edoProof = ['id' => $id, 'action' => 'signed_party', 'edo_operator' => 'Диадок', 'edo_external_id' => 'DOC-'.$id];
        $preview = run('cms_contract_action', $edoProof);
        check(!empty($preview['requires_confirmation']) && mb_strpos($preview['message'], 'вторая подпись') !== false && mb_strpos($preview['message'], 'отправка через ЭДО') !== false
            && row($id)['signed_party_at'] === null && count(run('cms_contract_get', ['id' => $id])['sends']) === 1, 'The dry run of the second signature tells the contract becomes active and the ЭДО sending is recorded; nothing is written');
        $both = run('cms_contract_action', $edoProof + ['confirm' => true]);
        check($both['sign_state'] === CmsContract::SIGN_BOTH && row($id)['status'] === CmsContract::STATUS_ACTIVE && $both['state'] === CmsContract::STATE_ACTIVE && $both['has_sign_proof'] === true,
            'signed_party with a confirmation: signed by both, active');
        check(count($both['sends']) === 2 && in_array('edo', array_column($both['sends'], 'method'), true), 'Both sendings are in the history: the mail one and the ЭДО one of the signature');

        // A child document.
        $child = run('cms_contract_create', ['parent_id' => $id, 'child_kind' => 'appendix', 'number' => '1', 'cms_company_id' => 0]);
        check((int)$child['parent_id'] === $id && (int)$child['cms_company_id'] === (int)$A->id && (int)$child['cms_contract_type_id'] === (int)$type->id && $child['parent']['id'] === $id,
            'An appendix takes the side and the kind of its contract');
        // Д1-15: an appendix needs its own file — the file of the main contract does not replace it.
        $message = refused('cms_contract_action', ['id' => (int)$child['id'], 'action' => 'sent', 'method' => 'edo', 'edo_operator' => 'diadoc', 'confirm' => true], 'Д1-15: an appendix without its own file is not sent');
        check(mb_strpos($message, CmsContract::CONTRACT_FILE_ERROR) !== false && CmsContract::findOne($id)->hasContractFile(), 'though the main contract has its file');
        refused('cms_contract_create', ['parent_id' => $id, 'child_kind' => 'something'], 'An unknown kind of a child document');
        refused('cms_contract_create', ['parent_id' => (int)$child['id'], 'child_kind' => 'appendix'], 'A child of a child');
        $main = run('cms_contract_list', ['cms_company_id' => (int)$A->id]);
        check(in_array($id, ids($main), true) && !in_array((int)$child['id'], ids($main), true), 'The list shows main contracts by default');
        check(ids(run('cms_contract_list', ['parent_id' => $id])) === [(int)$child['id']] && in_array((int)$child['id'], ids(run('cms_contract_list', ['cms_company_id' => (int)$A->id, 'with_children' => true])), true),
            'Children come by parent_id or with_children');
        $got = run('cms_contract_get', ['id' => $id]);
        check(count($got['children']) === 1 && $got['children'][0]['id'] === (int)$child['id'] && $got['children'][0]['state'] === CmsContract::STATE_DRAFT, 'cms_contract_get lists the children');

        // Filters equal the model's selections.
        foreach (['state' => ['active', 'draft', 'expired'], 'sign_state' => ['both', 'our', 'none']] as $filter => $values) {
            foreach ($values as $value) {
                $query = CmsContract::find()->forManager($admin)->cmsSite()->main()->andWhere(['cms_company_id' => (int)$A->id]);
                $filter === 'state' ? $query->state($value) : $query->signed($value);
                $want = array_map('intval', $query->select('id')->column());
                sort($want);
                check(ids(run('cms_contract_list', ['cms_company_id' => (int)$A->id, $filter => $value])) === $want, "The filter $filter=$value equals the selection of the model");
            }
        }
        check(ids(run('cms_contract_list', ['cms_company_id' => (int)$A->id, 'q' => $number, 'state' => 'active'])) === [$id], 'Search by the number');
        check(ids(run('cms_contract_list', ['cms_company_id' => (int)$A->id, 'end_from' => $dayText($today + 399 * CmsContract::DAY), 'end_to' => $dayText($today + 400 * CmsContract::DAY)])) === [$id]
            && ids(run('cms_contract_list', ['cms_company_id' => (int)$A->id, 'end_to' => $dayText($today + 399 * CmsContract::DAY), 'q' => $number])) === [], 'The term filter includes its borders');
        refused('cms_contract_list', ['state' => 'unknown'], 'An unknown state is an error, not an empty list');

        // Refusal, termination, back to work.
        $refusal = run('cms_contract_action', ['id' => $id, 'action' => 'refusal', 'side' => 'party', 'confirm' => true]);
        check(row($id)['status'] === CmsContract::STATUS_REFUSAL && $refusal['ends_planned_date'] === $dayText($today + 400 * CmsContract::DAY) && $refusal['refusal_side'] === 'party',
            'refusal: the contract acts until the end of its term by default');
        $preview = run('cms_contract_action', ['id' => $id, 'action' => 'terminate', 'reason' => 'Проверка']);
        check(!empty($preview['requires_confirmation']) && mb_strpos($preview['message'], 'закрыто: 1') !== false && row($id)['status'] === CmsContract::STATUS_REFUSAL, 'The dry run of a termination names the draft children');
        $terminated = run('cms_contract_action', ['id' => $id, 'action' => 'terminate', 'reason' => 'Проверка', 'confirm' => true]);
        check($terminated['state'] === CmsContract::STATE_TERMINATED && row((int)$child['id'])['status'] === CmsContract::STATUS_TERMINATED && $terminated['termination_reason'] === 'Проверка',
            'terminate: the contract and its draft children are closed');
        $message = refused('cms_contract_update', ['id' => $id, 'subject' => 'после расторжения'], 'A terminated contract is not edited');
        check(mb_strpos($message, 'Расторгнутый договор не редактируется') !== false, 'with the text of ContractService');
        $reopened = run('cms_contract_action', ['id' => $id, 'action' => 'reopen', 'confirm' => true]);
        check($reopened['state'] === CmsContract::STATE_DRAFT && $reopened['sign_state'] === CmsContract::SIGN_NONE && count($reopened['sends']) === 2, 'reopen (the administrator): a draft again, the sendings stay');
        // Д2-2а: that draft is marked as sent and has no signature now — reopen once more recalls its sendings
        // (the same rule of ContractService, no separate way in the API).
        check(in_array('reopen', $reopened['allowed_actions'], true) && !empty($reopened['sent_date'])
            && !array_filter($reopened['sends'], static fn($send) => $send['recalled'] !== false),
            'A sent draft without signatures may be returned to work; its sendings are not recalled yet');
        $preview = run('cms_contract_action', ['id' => $id, 'action' => 'reopen']);
        check(!empty($preview['requires_confirmation']) && mb_strpos($preview['message'], 'отмечена отозванной') !== false && mb_strpos($preview['message'], 'recalled=true') !== false
            && row($id)['sent_at'] !== null, 'The dry run of reopen for a sent unsigned draft tells about the recall and changes nothing');
        $recalled = run('cms_contract_action', ['id' => $id, 'action' => 'reopen', 'confirm' => true]);
        check($recalled['state'] === CmsContract::STATE_DRAFT && count($recalled['sends']) === 2 && !array_filter($recalled['sends'], static fn($send) => $send['recalled'] !== true)
            && empty($recalled['sent_date']) && row($id)['sent_at'] === null && row($id)['snapshot_at'] === null && !in_array('reopen', $recalled['allowed_actions'], true),
            'reopen of a sent unsigned draft: the sendings stay in the history as recalled, the contract is not sent any more');
        $message = refused('cms_contract_action', ['id' => $id, 'action' => 'reopen', 'confirm' => true], 'A draft that is not sent is not returned to work');
        check(mb_strpos($message, 'уже в работе') !== false, 'with the text of ContractService');

        // Step Д1-10. A replacement: the new contract becomes active — the old one ends the day before its start.
        $R = $company('замена через API', null);
        $rParty = $partyContractor($R);
        $signedByEdo = static function (array $create, string $document) use ($dayText, $today, $attachText): int {
            $made = run('cms_contract_create', $create);
            $attachText((int)$made['id']);
            run('cms_contract_action', ['id' => (int)$made['id'], 'action' => 'sent', 'method' => 'edo', 'edo_operator' => 'diadoc', 'edo_external_id' => $document,
                'sign_our' => true, 'date' => $dayText($today), 'confirm' => true]);
            run('cms_contract_action', ['id' => (int)$made['id'], 'action' => 'signed_party', 'date' => $dayText($today), 'confirm' => true]);

            return (int)$made['id'];
        };
        $rFields = ['cms_company_id' => (int)$R->id, 'cms_contract_type_id' => (int)$type->id, 'contractor_id' => (int)$rParty->id];
        $oldId = $signedByEdo($rFields + ['number' => $number.'-С', 'start_at' => $dayText($today - 30 * CmsContract::DAY)], 'R-OLD');
        $draftNew = run('cms_contract_create', $rFields + ['number' => $number.'-Н', 'replaces_contract_id' => $oldId, 'start_at' => $dayText($today)]);
        $newId = (int)$draftNew['id'];
        $attachText($newId);
        $old = run('cms_contract_get', ['id' => $oldId]);
        check($old['state'] === CmsContract::STATE_ACTIVE && $old['replaced_end_date'] === null && count($old['replaced_by']) === 1,
            'A replacing contract that is a draft changes nothing: the old one acts');
        run('cms_contract_action', ['id' => $newId, 'action' => 'sent', 'method' => 'edo', 'edo_operator' => 'diadoc', 'edo_external_id' => 'R-NEW', 'sign_our' => true, 'confirm' => true]);
        check(run('cms_contract_get', ['id' => $oldId])['replaced_end_date'] === null, 'sent and signed by us only: the old one still acts');
        $activated = run('cms_contract_action', ['id' => $newId, 'action' => 'signed_party', 'confirm' => true]);
        $old = run('cms_contract_get', ['id' => $oldId]);
        check($activated['state'] === CmsContract::STATE_ACTIVE && $old['state'] === CmsContract::STATE_REPLACED && $old['state_name'] === 'Заменён'
            && $old['replaced_end_date'] === $dayText(CmsContract::dayBefore($today)) && $old['last_day'] === $old['replaced_end_date'] && (int)$old['replaced_by'][0]['id'] === $newId,
            'The new contract is signed: the old one is «Заменён» from the start of the new one');
        check(ids(run('cms_contract_list', ['cms_company_id' => (int)$R->id, 'state' => 'replaced'])) === [$oldId]
            && ids(run('cms_contract_list', ['cms_company_id' => (int)$R->id, 'state' => 'active'])) === [$newId], 'The list filter knows the state «replaced»');
        check(!in_array('unreplace', $old['allowed_actions'], true), 'unreplace is not offered while the replacer acts');
        check(!in_array('refusal', $old['allowed_actions'], true) && !in_array('terminate', $old['allowed_actions'], true), 'A replaced contract offers no refusal and no termination');
        foreach ([['action' => 'refusal', 'side' => 'our'], ['action' => 'terminate', 'reason' => 'проверка']] as $call) {
            foreach ([false, true] as $confirm) {
                $message = refused('cms_contract_action', ['id' => $oldId, 'confirm' => $confirm] + $call, $call['action'].' of a replaced contract'.($confirm ? '' : ' (dry run)'));
                check(mb_strpos($message, 'Договор заменён другим') !== false && mb_strpos($message, $number.'-Н') === false, 'with the text of the interface, the replacer is not named');
            }
        }
        check(row($oldId)['status'] === CmsContract::STATUS_ACTIVE && row($oldId)['terminated_at'] === null, 'and nothing is written');
        $message = refused('cms_contract_action', ['id' => $oldId, 'action' => 'unreplace', 'confirm' => true], 'unreplace while the replacer acts');
        check(mb_strpos($message, $number.'-Н') === false, 'and the refusal does not name the replacer');
        $preview = run('cms_contract_action', ['id' => $newId, 'action' => 'reopen']);
        check(mb_strpos($preview['message'], 'unreplace') !== false && mb_strpos($preview['message'], 'подтверждать перестанут') !== false,
            'The dry run of reopen tells about the replaced contract and about the confirmations');
        run('cms_contract_action', ['id' => $newId, 'action' => 'reopen', 'confirm' => true]);
        $old = run('cms_contract_get', ['id' => $oldId]);
        check($old['state'] === CmsContract::STATE_REPLACED && in_array('unreplace', $old['allowed_actions'], true), 'reopen of the new one does not restore the old one; unreplace is allowed now');
        $preview = run('cms_contract_action', ['id' => $oldId, 'action' => 'unreplace']);
        check(!empty($preview['requires_confirmation']) && row($oldId)['replaced_end_at'] !== null, 'The dry run of unreplace writes nothing');
        $restored = run('cms_contract_action', ['id' => $oldId, 'action' => 'unreplace', 'confirm' => true]);
        check($restored['state'] === CmsContract::STATE_ACTIVE && $restored['replaced_end_date'] === null, 'unreplace: the old contract acts by its own term again');
        check(in_array('refusal', $restored['allowed_actions'], true) && in_array('terminate', $restored['allowed_actions'], true), 'and refusal and terminate are allowed again');

        // Step Д1-11 (В5): through ЭДО the operator is required also when the contract has a file to send.
        $withFile = (int)run('cms_contract_create', $rFields + ['number' => $number.'-ОП'])['id'];
        $itsFile = (int)CmsContract::findOne($withFile)->attachFiles([$project('oper.pdf')], \skeeks\cms\models\CmsContractFile::ROLE_DRAFT)[0]->storage_file_id;
        foreach ([[], ['cms_storage_file_id' => $itsFile], ['sign_our' => true]] as $more) {
            foreach ([false, true] as $confirm) {
                $message = refused('cms_contract_action', ['id' => $withFile, 'action' => 'sent', 'method' => 'edo', 'confirm' => $confirm] + $more, 'sent through ЭДО without the operator, with a file');
                check(mb_strpos($message, CmsContract::SENT_EDO_ERROR) !== false, 'with the text of the interface');
            }
        }
        check(!CmsContractSend::find()->andWhere(['cms_contract_id' => $withFile])->exists(), 'and no sending is written');
        // (Б3) A role of a file never comes through the API either.
        refused('cms_contract_update', ['id' => $withFile, 'file_roles' => [$itsFile => 'scan']], 'file_roles in an update');
        refused('cms_contract_update', ['id' => $withFile, 'attributes' => ['newFilesRole' => 'scan', 'fileRoles' => [$itsFile => 'signed_both']]], 'newFilesRole and fileRoles in attributes');
        check(CmsContract::findOne($withFile)->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_DRAFT) === [$itsFile] && !CmsContract::findOne($withFile)->hasSignProof(),
            'The file stays the text of the contract');

        // Step Д1-10, the addition: the number of the ЭДО document is optional, the operator is what confirms.
        $bareId = (int)run('cms_contract_create', $rFields + ['number' => $number.'-БН'])['id'];
        $attachText($bareId);
        $bareSent = run('cms_contract_action', ['id' => $bareId, 'action' => 'sent', 'method' => 'edo', 'edo_operator' => 'diadoc', 'confirm' => true]);
        check(count($bareSent['sends']) === 1 && $bareSent['sends'][0]['edo_external_id'] === null && $bareSent['has_sign_proof'] === true,
            'sent through ЭДО with the operator and without a number is accepted and confirms');
        refused('cms_contract_action', ['id' => $bareId, 'action' => 'sent', 'method' => 'edo', 'edo_operator' => 'other', 'confirm' => true], 'sent through ЭДО with «other» and no name');
        $linkId = (int)run('cms_contract_create', $rFields + ['number' => $number.'-СС'])['id'];
        $attachText($linkId);
        run('cms_contract_action', ['id' => $linkId, 'action' => 'signed_our', 'confirm' => true]);
        $message = refused('cms_contract_action', ['id' => $linkId, 'action' => 'signed_party', 'confirm' => true], 'The second signature without a confirmation');
        check(mb_strpos($message, 'номер документа') === false, 'and its text no longer asks for a number');
        $docLink = 'https://diadoc.kontur.ru/Document/Show?letterId=1&documentId='.str_repeat('b', 400);
        $byOperator = run('cms_contract_action', ['id' => $linkId, 'action' => 'signed_party', 'edo_operator' => 'diadoc', 'confirm' => true]);
        check($byOperator['state'] === CmsContract::STATE_ACTIVE && $byOperator['sends'][0]['edo_external_id'] === null,
            'signed_party with the operator alone: the ЭДО sending is recorded, the contract is active');
        $withLink = run('cms_contract_action', ['id' => $linkId, 'action' => 'sent', 'method' => 'edo', 'edo_operator' => 'diadoc', 'edo_external_id' => $docLink, 'confirm' => true]);
        check(in_array($docLink, array_column($withLink['sends'], 'edo_external_id'), true), 'A link to the document is kept whole');

        // The sides of the reopened contract are changed: the earlier ЭДО document no longer confirms.
        $kept = run('cms_contract_get', ['id' => $newId]);
        check($kept['has_sign_proof'] === true && $kept['sends'][0]['stale'] === false, 'After reopen the confirmation still stands');
        $rParty2 = $partyContractor($R);
        $changed = run('cms_contract_update', ['id' => $newId, 'contractor_id' => (int)$rParty2->id]);
        check($changed['has_sign_proof'] === false && $changed['sends'][0]['stale'] === true && $changed['sent_date'] === null,
            'A change of the requisites of the side: the sending is marked stale and confirms nothing');
        run('cms_contract_action', ['id' => $newId, 'action' => 'signed_our', 'confirm' => true]);
        $message = refused('cms_contract_action', ['id' => $newId, 'action' => 'signed_party', 'confirm' => true], 'The second signature with the old ЭДО document only');
        check(mb_strpos($message, CmsContract::SIGN_PROOF_WINDOW_ERROR) !== false, 'with the text of the window');
        $again = run('cms_contract_action', ['id' => $newId, 'action' => 'signed_party', 'edo_operator' => 'diadoc', 'edo_external_id' => 'R-NEW-2', 'confirm' => true]);
        check($again['state'] === CmsContract::STATE_ACTIVE && $again['has_sign_proof'] === true
            && run('cms_contract_get', ['id' => $oldId])['state'] === CmsContract::STATE_REPLACED, 'A new ЭДО document confirms; the old contract is replaced again');
        // Step Д1-11 (В1): the start of an acting replacer is not moved through the API either.
        $message = refused('cms_contract_update', ['id' => $newId, 'start_at' => $dayText($today + 10 * CmsContract::DAY)], 'The start of an acting contract that has replaced another one');
        check(mb_strpos($message, 'дату начала изменить нельзя') !== false && mb_strpos($message, $number.'-С') === false && (int)row($newId)['start_at'] === $today,
            'with the text of the interface; the old contract is not named, the start stays');
    });

    // ----------------------------------------------------------------- access by levels
    $expect = ['none' => false, CrmAccess::LEVEL_DEAL => false, CrmAccess::LEVEL_EDIT => false, CrmAccess::LEVEL_FULL => true];
    foreach ($expect as $level => $seesAll) {
        $group('access: level '.$level, function () use ($level, $seesAll, $company, $contract, $admin, $worker, $type) {
            $A = $company('доступ '.$level, $level === 'none' ? null : $level);
            $foreign = $contract(['cms_company_id' => (int)$A->id, 'number' => 'ЧУЖОЙ-'.mt_rand(100000, 999999), 'worker_id' => (int)$admin->id, 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => time() - 86400 * 30]);
            $own = $contract(['cms_company_id' => (int)$A->id, 'number' => 'СВОЙ-'.mt_rand(100000, 999999), 'worker_id' => (int)$worker->id, 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => time() - 86400 * 30]);
            $replacing = $contract(['cms_company_id' => (int)$A->id, 'number' => 'ЗАМЕНА-'.mt_rand(100000, 999999), 'worker_id' => (int)$worker->id, 'replaces_contract_id' => (int)$foreign->id]);
            actAs($worker);

            $want = array_map('intval', CmsContract::find()->forManager($worker)->andWhere(['cms_company_id' => (int)$A->id])->select('id')->column());
            sort($want);
            $list = run('cms_contract_list', ['cms_company_id' => (int)$A->id]);
            check(ids($list) === $want, "[$level] cms_contract_list equals forManager() of the employee");
            check(in_array((int)$own->id, ids($list), true), "[$level] his own contract (the responsible) is seen");
            check(in_array((int)$foreign->id, ids($list), true) === $seesAll, "[$level] a contract of another employee is ".($seesAll ? 'seen' : 'hidden'));
            check((mb_strpos(text($list), (string)$foreign->number) !== false) === $seesAll, "[$level] and its number is ".($seesAll ? 'in' : 'not in').' the answer');
            check(run('cms_contract_get', ['id' => (int)$own->id])['id'] === (int)$own->id, "[$level] cms_contract_get of his own");
            if ($seesAll) {
                check(run('cms_contract_get', ['id' => (int)$foreign->id])['id'] === (int)$foreign->id, "[$level] cms_contract_get of the other one");
            } else {
                $message = refused('cms_contract_get', ['id' => (int)$foreign->id], "[$level] cms_contract_get of a hidden contract");
                check(mb_strpos($message, (string)$foreign->number) === false, "[$level] the refusal does not name it");
                refused('cms_contract_update', ['id' => (int)$foreign->id, 'subject' => 'x'], "[$level] cms_contract_update of a hidden contract");
                refused('cms_contract_action', ['id' => (int)$foreign->id, 'action' => 'terminate', 'confirm' => true], "[$level] cms_contract_action of a hidden contract");
                check(row((int)$foreign->id)['status'] === CmsContract::STATUS_ACTIVE, "[$level] and it is not changed");
                refused('cms_contract_create', ['parent_id' => (int)$foreign->id, 'child_kind' => 'appendix'], "[$level] an appendix to a hidden contract");
                refused('cms_contract_list', ['available_for_deal_id' => 2147483647], "[$level] contracts for a service he does not see");
            }
            // A contract replaced by his own one: named only when he sees it.
            $got = run('cms_contract_get', ['id' => (int)$replacing->id]);
            $replaces = $got['replaces'];
            check($seesAll ? ($replaces['id'] ?? null) === (int)$foreign->id : $replaces === ['hidden' => true], "[$level] the replaced contract is ".($seesAll ? 'named' : 'only marked hidden'));
            // Д1-5 (review 2, 22): a hidden related contract leaves no id and no number anywhere in the answer.
            check($got['replaces_hidden'] === !$seesAll && array_key_exists('replaces_contract_id', $got) === $seesAll
                && (mb_strpos(text($got), (string)$foreign->number) !== false) === $seesAll,
                "[$level] replaces_contract_id and the number of the replaced contract are ".($seesAll ? 'given' : 'not given'));
            $listed = array_values(array_filter(run('cms_contract_list', ['cms_company_id' => (int)$A->id])['items'], static fn($item) => (int)$item['id'] === (int)$replacing->id))[0];
            check(array_key_exists('replaces_contract_id', $listed) === $seesAll && $listed['replaces_hidden'] === !$seesAll, "[$level] the same in cms_contract_list");

            // His own additional agreement to the foreign contract, and a foreign appendix to his own contract.
            actAs($admin);
            $ownAddendum = $contract(['parent_id' => (int)$foreign->id, 'child_kind' => CmsContract::CHILD_ADDENDUM, 'number' => 'ДС-'.mt_rand(100000, 999999), 'worker_id' => (int)$worker->id]);
            $foreignAppendix = $contract(['parent_id' => (int)$own->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'number' => 'ЧУЖОЕ-ПРИЛ-'.mt_rand(100000, 999999), 'worker_id' => (int)$admin->id]);
            CmsContract::updateAll(['created_by' => (int)$admin->id], ['id' => [(int)$foreignAppendix->id, (int)$ownAddendum->id]]);
            actAs($worker);
            $got = run('cms_contract_get', ['id' => (int)$ownAddendum->id]);
            check($got['is_child'] === true && $got['parent_hidden'] === !$seesAll && array_key_exists('parent_id', $got) === $seesAll
                && ($seesAll ? ($got['parent']['id'] ?? null) === (int)$foreign->id : $got['parent'] === ['hidden' => true])
                && (mb_strpos(text($got), (string)$foreign->number) !== false) === $seesAll,
                "[$level] the parent of his agreement is ".($seesAll ? 'named' : 'only marked hidden: no parent_id, no number'));
            $got = run('cms_contract_get', ['id' => (int)$own->id]);
            check((in_array((int)$foreignAppendix->id, array_column($got['children'], 'id'), true)) === $seesAll && $got['children_hidden'] === ($seesAll ? 0 : 1)
                && (mb_strpos(text($got), (string)$foreignAppendix->number) !== false) === $seesAll,
                "[$level] a foreign appendix of his contract is ".($seesAll ? 'listed' : 'only counted in children_hidden'));
            // Review 1: the term of the parent is changed only by who sees the parent.
            $endBefore = row((int)$foreign->id)['end_at'];
            $newEnd = date('Y-m-d', time() + 86400 * 700);
            if ($seesAll) {
                run('cms_contract_update', ['id' => (int)$ownAddendum->id, 'parent_end_at' => $newEnd]);
                check((string)row((int)$foreign->id)['end_at'] !== (string)$endBefore, "[$level] his agreement changes the term of the contract he sees");
            } else {
                $message = refused('cms_contract_update', ['id' => (int)$ownAddendum->id, 'parent_end_at' => $newEnd], "[$level] parent_end_at of a hidden contract");
                check((string)row((int)$foreign->id)['end_at'] === (string)$endBefore && mb_strpos($message, (string)$foreign->number) === false,
                    "[$level] the term of the hidden contract is not changed and it is not named");
                refused('cms_contract_list', ['parent_id' => (int)$foreign->id], "[$level] a hidden contract is not a parent_id filter");
                refused('cms_contract_list', ['replaces_contract_id' => (int)$foreign->id], "[$level] nor a replaces_contract_id filter");
            }

            // Review 5: files — the protected download of the contract, never the public address of the storage.
            actAs($admin);
            $session = Yii::$app->session;
            if (!$session->isActive) { ini_set('session.use_cookies', '0'); $session->setId(bin2hex(random_bytes(16))); $session->open(); }
            $token = static fn(string $name) => \skeeks\cms\services\TemporaryUploads::putBytes('%PDF-1.4 contract api test', $name)['token'];
            $ownFile = (int)$own->attachFiles([$token('own.pdf')], \skeeks\cms\models\CmsContractFile::ROLE_DRAFT)[0]->storage_file_id;
            $foreignFile = (int)$foreign->attachFiles([$token('foreign.pdf')], \skeeks\cms\models\CmsContractFile::ROLE_DRAFT)[0]->storage_file_id;
            $publicSrc = (string)\skeeks\cms\models\CmsStorageFile::findOne($ownFile)->src;
            actAs($worker);
            $files = run('cms_contract_get', ['id' => (int)$own->id])['files'];
            check(count($files) === 1 && !array_key_exists('url', $files[0]) && mb_strpos((string)$files[0]['download_url'], 'admin-cms-contract/file') !== false
                && mb_strpos((string)$files[0]['download_url'], 'pk='.(int)$own->id) !== false && mb_strpos(text($files), $publicSrc) === false,
                "[$level] a file of the contract has the protected download_url, not the storage address");
            $viaStorage = run('cms_storage_file_get', ['id' => $ownFile]);
            check($viaStorage['url'] === null && !empty($viaStorage['contract_file']) && mb_strpos(text($viaStorage), $publicSrc) === false && !isset($viaStorage['cluster_file']),
                "[$level] cms_storage_file_get of his contract file gives no public address or storage path");
            if (!$seesAll) {
                $message = refused('cms_storage_file_get', ['id' => $foreignFile], "[$level] cms_storage_file_get of a file of a hidden contract");
                check($message === refused('cms_storage_file_get', ['id' => 2147483647], 'a missing file') || mb_strpos($message, 'not found') !== false,
                    "[$level] with the answer of a missing file");
            }
            $inStorageList = array_column(run('cms_storage_file_list', ['limit' => 100])['items'], 'id');
            check(!in_array($ownFile, array_map('intval', $inStorageList), true) && !in_array($foreignFile, array_map('intval', $inStorageList), true),
                "[$level] files of contracts are not in cms_storage_file_list");

            // Creating for the client: the rule of the model under the same employee, nothing of its own in the API.
            $probe = new CmsContract(['cms_company_id' => (int)$A->id, 'cms_contract_type_id' => (int)$type->id]);
            $allowed = $probe->validate();
            $before = (int)CmsContract::find()->andWhere(['cms_company_id' => (int)$A->id])->count();
            try {
                run('cms_contract_create', ['cms_company_id' => (int)$A->id, 'cms_contract_type_id' => (int)$type->id]);
                $created = true;
                $message = '';
            } catch (Throwable $e) {
                $created = false;
                $message = $e->getMessage();
            }
            check($created === $allowed && ((int)CmsContract::find()->andWhere(['cms_company_id' => (int)$A->id])->count() === $before + ($allowed ? 1 : 0)),
                "[$level] cms_contract_create for the client is ".($allowed ? 'allowed' : 'refused').', as the form');
            check($level !== 'none' || (!$created && mb_strpos($message, (string)$A->name) === false), "[$level] a hidden client is refused and not named");
            check($level !== CrmAccess::LEVEL_FULL || $created, "[$level] full access creates a contract");

            // Only the administrator returns a contract to work.
            $message = refused('cms_contract_action', ['id' => (int)$own->id, 'action' => 'reopen', 'confirm' => true], "[$level] reopen by an employee");
            check(mb_strpos($message, 'только администратор') !== false && !in_array('reopen', run('cms_contract_get', ['id' => (int)$own->id])['allowed_actions'], true), "[$level] with the text of ContractService, and not offered");
        });
    }

    // ------------------------------------------------- the journal: cms_log_list and cms_log_get (step Д1-12)
    // An entry of the journal is given to who sees it in the feed of a card (CrmAccess::journalCondition()).
    foreach ($expect as $level => $seesAll) {
        $group('the journal: level '.$level, function () use ($level, $seesAll, $company, $contract, $admin, $worker) {
            $A = $company('журнал '.$level, $level === 'none' ? null : $level);
            $active = ['status' => CmsContract::STATUS_ACTIVE, 'start_at' => time() - 86400 * 30];
            $foreign = $contract(['cms_company_id' => (int)$A->id, 'number' => 'ЖУРНАЛ-ЧУЖОЙ-'.mt_rand(100000, 999999), 'worker_id' => (int)$admin->id] + $active);
            $own = $contract(['cms_company_id' => (int)$A->id, 'number' => 'ЖУРНАЛ-СВОЙ-'.mt_rand(100000, 999999), 'worker_id' => (int)$worker->id] + $active);
            $secret = 'ЭДО-ЖУРНАЛ-'.mt_rand(100000, 999999);
            $feed = \skeeks\cms\contract\ContractFeed::class;
            $hiddenLog = $feed::write($foreign, $feed::TYPE_SENT, 'Отправлен через ЭДО, документ '.$secret, ['edo_external_id' => $secret, 'recipient' => 'получатель '.$secret]);
            $ownLog = $feed::write($own, $feed::TYPE_SENT, 'Отправлен по почте');
            $linkLog = $feed::write($own, $feed::TYPE_REPLACES, 'Заменил прежний договор', ['other_contract_id' => (int)$foreign->id]);
            $termLog = $feed::write($own, $feed::TYPE_TERM_CHANGED, 'Срок изменён доп. соглашением: было с 01.01.2026, стало с 01.02.2026', ['addendum_id' => (int)$foreign->id]);
            $note = 'ЗАМЕТКА-ЖУРНАЛ-'.mt_rand(100000, 999999);
            $comment = new \skeeks\cms\models\CmsLog(['log_type' => \skeeks\cms\models\CmsLog::LOG_TYPE_COMMENT, 'comment' => $note,
                'model_code' => $A->skeeksModelCode, 'model_id' => (int)$A->id, 'cms_company_id' => (int)$A->id]);
            $comment->save(false);
            $sent = ['log_type' => $feed::TYPE_SENT, 'cms_company_id' => (int)$A->id];
            $missing = refused('cms_log_get', ['id' => 2147483647], "[$level] cms_log_get of a missing entry");

            // The administrator: the same calls return the control entries — the checks below are not empty.
            actAs($admin);
            $all = run('cms_log_list', $sent);
            check(ids($all) === [(int)$hiddenLog->id, (int)$ownLog->id] && mb_strpos(text($all), $secret) !== false, "[$level] the administrator gets both entries of the sending");
            check(run('cms_log_get', ['id' => (int)$hiddenLog->id])['data']['edo_external_id'] === $secret, "[$level] and the entry of the other contract by its id");
            check(run('cms_log_get', ['id' => (int)$linkLog->id])['data']['other_contract_id'] === (int)$foreign->id
                && run('cms_log_get', ['id' => (int)$termLog->id])['data']['addendum_id'] === (int)$foreign->id, "[$level] and the ids of the related contracts in the data of an entry");
            check(mb_strpos(text(run('cms_log_list', ['model_code' => $A->skeeksModelCode, 'model_id' => (int)$A->id, 'limit' => 100])), $note) !== false,
                "[$level] and the comment of the company");
            check((int)array_sum(array_column(run('cms_log_stats', ['group_by' => 'type', 'filters' => $sent])['items'], 'value')) === 2, "[$level] the statistics count both");

            actAs($worker);
            check(CmsContract::find()->forManager($worker)->andWhere(['id' => (int)$own->id])->exists()
                && CmsContract::find()->forManager($worker)->andWhere(['id' => (int)$foreign->id])->exists() === $seesAll, "[$level] fixture: his contract is seen, the other one ".($seesAll ? 'too' : 'is not'));
            $list = run('cms_log_list', $sent);
            check(ids($list) === ($seesAll ? [(int)$hiddenLog->id, (int)$ownLog->id] : [(int)$ownLog->id]), "[$level] cms_log_list: the entries of the contracts he sees, no other");
            check((mb_strpos(text($list), $secret) !== false) === $seesAll && (mb_strpos(text($list), (string)$foreign->number) !== false) === $seesAll,
                "[$level] the document of ЭДО and the number of the other contract are ".($seesAll ? 'in' : 'not in').' the answer');
            // [the filter, the comment of the client is among what the administrator gets by it]
            foreach ([[['q' => $secret], false], [['q' => (string)$foreign->number], false], [['q' => $note], true],
                         [['model_code' => $A->skeeksModelCode, 'model_id' => (int)$A->id, 'limit' => 100], true],
                         [['cms_company_id' => (int)$A->id, 'limit' => 100], true]] as $n => [$filter, $withNote]) {
                $found = text(run('cms_log_list', $filter));
                check((mb_strpos($found, $secret) !== false) === ($seesAll && !isset($filter['q']) || $seesAll && $filter['q'] !== $note)
                    && (mb_strpos($found, (string)$foreign->number) !== false) === ($seesAll && (!isset($filter['q']) || $filter['q'] !== $note))
                    && (mb_strpos($found, $note) !== false) === ($seesAll && $withNote),
                    "[$level] cms_log_list, filter ".($n + 1).': the hidden contract and the comment of the client are '.($seesAll ? 'given' : 'not given'));
            }
            check((int)array_sum(array_column(run('cms_log_stats', ['group_by' => 'type', 'filters' => $sent])['items'], 'value')) === ($seesAll ? 2 : 1),
                "[$level] cms_log_stats counts what he sees");
            check(run('cms_log_get', ['id' => (int)$ownLog->id])['id'] === (int)$ownLog->id, "[$level] cms_log_get of the entry of his contract");
            if ($seesAll) {
                check(run('cms_log_get', ['id' => (int)$hiddenLog->id])['id'] === (int)$hiddenLog->id, "[$level] cms_log_get of the entry of the other contract");
                check(run('cms_log_get', ['id' => (int)$comment->id])['comment'] === $note, "[$level] cms_log_get of the comment of the client");
            } else {
                foreach (['the entry of a hidden contract' => $hiddenLog, 'the comment of a client he does not see whole' => $comment] as $what => $entry) {
                    $message = refused('cms_log_get', ['id' => (int)$entry->id], "[$level] cms_log_get of $what");
                    check(str_replace((string)$entry->id, '2147483647', $message) === $missing && mb_strpos($message, $secret) === false,
                        "[$level] $what: the same answer as for a missing one");
                    refused('cms_log_comment_pin', ['id' => (int)$entry->id, 'is_pinned' => true], "[$level] cms_log_comment_pin of $what");
                }
            }
            // The ids of the related contracts in the data of an entry (the review, п. 8).
            $link = run('cms_log_get', ['id' => (int)$linkLog->id]);
            $term = run('cms_log_get', ['id' => (int)$termLog->id]);
            check(array_key_exists('other_contract_id', $link['data']) === $seesAll && array_key_exists('addendum_id', $term['data']) === $seesAll
                && $link['data']['id'] === (int)$own->id, "[$level] the related contract in the data of an entry is ".($seesAll ? 'named by its id' : 'not named'));
            $page = run('cms_log_list', ['log_type' => [$feed::TYPE_REPLACES, $feed::TYPE_TERM_CHANGED], 'cms_company_id' => (int)$A->id]);
            check(ids($page) === [(int)$linkLog->id, (int)$termLog->id] && (mb_strpos(text($page), '"other_contract_id"') !== false) === $seesAll
                && (mb_strpos(text($page), '"addendum_id"') !== false) === $seesAll, "[$level] the same in cms_log_list");
            if ($level !== 'none') {
                // Д1-14: the history of the client reads the same feed — by the rule of the card.
                $history = text(run('cms_crm_history_get', ['record_type' => 'company', 'record_id' => (int)$A->id, 'limit' => 100]));
                check((mb_strpos($history, $secret) !== false) === $seesAll && (mb_strpos($history, $note) !== false) === $seesAll,
                    "[$level] cms_crm_history_get: the mark of the hidden contract and the comment of the client are ".($seesAll ? 'given' : 'not given'));
                actAs($admin);
                $proof = text(run('cms_crm_history_get', ['record_type' => 'company', 'record_id' => (int)$A->id, 'limit' => 100]));
                check(mb_strpos($proof, $secret) !== false && mb_strpos($proof, $note) !== false, "[$level] cms_crm_history_get: the administrator gets both (the check is not empty)");
                actAs($worker);
                $timeline = text(run('cms_company_timeline_get', ['id' => (int)$A->id, 'limit' => 100]));
                check((mb_strpos($timeline, $secret) !== false) === $seesAll && (mb_strpos($timeline, '"other_contract_id"') !== false) === $seesAll
                    && (mb_strpos($timeline, '"addendum_id"') !== false) === $seesAll && (mb_strpos($timeline, (string)$foreign->number) !== false) === $seesAll,
                    "[$level] cms_company_timeline_get: the hidden contract is ".($seesAll ? 'given' : 'neither given nor named by its id'));
            }
        });
    }

    // ------------------------------------------------------------ the contract of a service
    $group('the contract of a service', function () use ($company, $contract, $service, $admin, $worker) {
        $A = $company('услуги', CrmAccess::LEVEL_EDIT);
        $B = $company('услуги, другая', CrmAccess::LEVEL_EDIT);
        $active = ['status' => CmsContract::STATUS_ACTIVE, 'start_at' => time() - 86400 * 30];
        $hidden = $contract(['cms_company_id' => (int)$A->id, 'number' => 'СКРЫТЫЙ-'.mt_rand(100000, 999999), 'worker_id' => (int)$admin->id] + $active);
        $hidden2 = $contract(['cms_company_id' => (int)$A->id, 'number' => 'СКРЫТЫЙ2-'.mt_rand(100000, 999999), 'worker_id' => (int)$admin->id] + $active);
        $own = $contract(['cms_company_id' => (int)$A->id, 'number' => 'СВОЙ-'.mt_rand(100000, 999999), 'worker_id' => (int)$worker->id] + $active);
        $ownB = $contract(['cms_company_id' => (int)$B->id, 'number' => 'СВОЙ-Б-'.mt_rand(100000, 999999), 'worker_id' => (int)$worker->id] + $active);
        $appendix = $contract(['parent_id' => (int)$own->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'number' => '1', 'worker_id' => (int)$worker->id]);
        $mine = $service($A, $worker, 'своя услуга');
        $free = $service($A, $worker, 'услуга без договора');
        $theirs = $service($A, $admin, 'услуга администратора');
        // The administrator linked the employee's service to a contract the employee does not see.
        CmsDeal::updateAll(['cms_contract_id' => (int)$hidden->id], ['id' => (int)$mine->id]);
        CmsDeal::updateAll(['cms_contract_id' => (int)$own->id], ['id' => (int)$theirs->id]);

        actAs($worker);
        check(CmsDeal::find()->forManager($worker)->andWhere(['id' => (int)$mine->id])->exists() && !CmsDeal::find()->forManager($worker)->andWhere(['id' => (int)$theirs->id])->exists()
            && !CmsContract::find()->forManager($worker)->andWhere(['id' => [(int)$hidden->id, (int)$hidden2->id]])->exists()
            && CmsContract::find()->forManager($worker)->andWhere(['id' => (int)$own->id])->exists(),
            'Fixture: the employee sees his service and his contract, not the administrator\'s ones');
        $linked = static fn(int $id) => (int)(new Query())->from('{{%cms_deal}}')->where(['id' => $id])->select('cms_contract_id')->scalar();

        // Reading: «указан», nothing else.
        $got = run('cms_deal_get', ['id' => (int)$mine->id]);
        check(!array_key_exists('cms_contract_id', $got) && $got['contract_set'] === true && $got['contract_hidden'] === true && $got['contract'] === null,
            'cms_deal_get: a hidden contract is only «указан»');
        check(mb_strpos(text($got), (string)$hidden->number) === false && mb_strpos(text($got), '"'.$hidden->id.'"') === false, 'neither its number nor its id is in the answer');
        $list = run('cms_deal_list', ['cms_company_id' => (int)$A->id]);
        $item = array_values(array_filter($list['items'], static fn($one) => (int)$one['id'] === (int)$mine->id))[0];
        check(!array_key_exists('cms_contract_id', $item) && $item['contract_set'] === true && !empty($item['contract_hidden']) && mb_strpos(text($list), (string)$hidden->number) === false,
            'cms_deal_list: the same');
        $item = array_values(array_filter($list['items'], static fn($one) => (int)$one['id'] === (int)$free->id))[0];
        check(array_key_exists('cms_contract_id', $item) && $item['cms_contract_id'] === null && $item['contract_set'] === false && $item['contract'] === null, 'A service without a contract says so');

        // The list filters.
        check(in_array((int)$mine->id, ids(run('cms_deal_list', ['cms_company_id' => (int)$A->id, 'contract_control' => 'has'])), true)
            && ids(run('cms_deal_list', ['cms_company_id' => (int)$A->id, 'contract_control' => 'none'])) === [(int)$free->id], 'contract_control: has / none');
        foreach (['none', 'active_none', 'ended', 'has'] as $control) {
            $want = array_map('intval', CmsDeal::find()->forManager($worker)->andWhere(['cms_company_id' => (int)$A->id])->contractControl($control)->select('id')->column());
            sort($want);
            check(ids(run('cms_deal_list', ['cms_company_id' => (int)$A->id, 'contract_control' => $control])) === $want, "contract_control=$control equals CmsDealQuery::contractControl()");
        }
        refused('cms_deal_list', ['contract_control' => 'something'], 'An unknown contract_control');
        $message = refused('cms_deal_list', ['cms_contract_id' => (int)$hidden->id], 'A hidden contract is not a filter of services');
        check($message === refused('cms_deal_list', ['cms_contract_id' => 2147483647], 'A missing contract as a filter'), 'with the same answer as a missing one');

        // Writing: through the model; a hidden contract is not accepted and not told apart from a missing one.
        $message = refused('cms_deal_update', ['id' => (int)$free->id, 'cms_contract_id' => (int)$hidden2->id], 'A hidden contract is not linked');
        check($message === refused('cms_deal_update', ['id' => (int)$free->id, 'cms_contract_id' => 2147483647], 'A missing contract') && mb_strpos($message, (string)$hidden2->number) === false,
            'with the same answer as a missing one, unnamed');
        $message = refused('cms_deal_update', ['id' => (int)$free->id, 'attributes' => ['cms_contract_id' => (int)$ownB->id]], 'A contract of another client');
        check($message !== '' && mb_strpos($message, 'другим клиентом') === false && mb_strpos($message, (string)$ownB->number) === false,
            'an employee gets the one answer of an unavailable contract, not the reason (CmsDeal::validateContract())');
        refused('cms_deal_update', ['id' => (int)$free->id, 'cms_contract_id' => (int)$appendix->id], 'An appendix is not a contract of a service');
        refused('cms_deal_update', ['id' => (int)$free->id, 'cms_contract_id' => (int)$own->id], 'A token without the write scope links nothing', true);
        check($linked((int)$free->id) === 0, 'Refused calls linked nothing');

        $available = run('cms_contract_list', ['available_for_deal_id' => (int)$free->id]);
        $want = array_map('intval', $free->availableContracts($worker)->select(CmsContract::tableName().'.id')->column());
        sort($want);
        check(ids($available) === $want && $want === [(int)$own->id], 'available_for_deal_id equals CmsDeal::availableContracts(): his contract of this client only');
        $saved = run('cms_deal_update', ['id' => (int)$free->id, 'cms_contract_id' => (int)$own->id]);
        check($linked((int)$free->id) === (int)$own->id && $saved['cms_contract_id'] === (int)$own->id && $saved['contract_set'] === true && empty($saved['contract_hidden'])
            && $saved['contract']['id'] === (int)$own->id && $saved['contract']['state'] === CmsContract::STATE_ACTIVE, 'His own contract is linked and named');
        check(ids(run('cms_deal_list', ['cms_contract_id' => (int)$own->id])) === [(int)$free->id], 'cms_deal_list by a contract he sees: only the services he sees');

        // A service under a hidden contract is edited without touching the link; the same id back changes nothing.
        $renamed = run('cms_deal_update', ['id' => (int)$mine->id, 'name' => 'Проверка договоров API: переименована']);
        check($linked((int)$mine->id) === (int)$hidden->id && $renamed['contract_hidden'] === true, 'Editing a service under a hidden contract keeps the link');

        // The services of a contract: seen ones and the number of hidden ones.
        $card = run('cms_contract_get', ['id' => (int)$own->id]);
        check(array_column($card['deals'], 'id') === [(int)$free->id] && $card['deals_total'] === 2 && $card['deals_hidden'] === 1 && mb_strpos(text($card), (string)$theirs->name) === false,
            'cms_contract_get: his service, and one more that is hidden and not named');

        $cleared = run('cms_deal_update', ['id' => (int)$free->id, 'cms_contract_id' => null]);
        check($linked((int)$free->id) === 0 && $cleared['cms_contract_id'] === null && $cleared['contract_set'] === false, 'null removes the link');

        // The administrator sees everything.
        actAs($admin);
        $got = run('cms_deal_get', ['id' => (int)$mine->id]);
        check($got['cms_contract_id'] === (int)$hidden->id && $got['contract']['number'] === $hidden->number && empty($got['contract_hidden']), 'The administrator gets the contract of the service');
        $created = run('cms_deal_create', ['name' => 'Проверка договоров API: новая услуга', 'description' => '', 'cms_company_id' => (int)$A->id, 'cms_deal_type_id' => (int)$mine->cms_deal_type_id,
            'amount' => 0, 'currency_code' => 'RUB', 'start_at' => time(), 'cms_contract_id' => (int)$hidden2->id]);
        check($linked((int)$created['id']) === (int)$hidden2->id && run('cms_contract_get', ['id' => (int)$own->id])['deals_hidden'] === 0, 'cms_deal_create takes the contract; nothing is hidden from the administrator');
    });

    echo 'OK '.$checks." checks\n";
} catch (Throwable $e) {
    echo 'FAIL after '.$checks.' checks: '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().")\n";
    exit(1);
}
