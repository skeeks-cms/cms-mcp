<?php

namespace skeeks\cms\mcp;

use skeeks\cms\mcp\services\ApiLogService;
use skeeks\cms\mcp\tools\ChangeSetArgument;
use skeeks\cms\mcp\tools\ChangeSetsInterface;
use skeeks\cms\mcp\tools\DraftTool;
use skeeks\cms\mcp\tools\McpToolInterface;
use skeeks\cms\mcp\tools\McpToolProviderInterface;
use yii\base\Component;
use yii\base\InvalidConfigException;
use skeeks\cms\rbac\CmsManager;
use yii\helpers\Json;
use yii\web\ForbiddenHttpException;

class McpComponent extends Component
{
    public $serverName = 'skeeks-cms';
    public $serverVersion = '1.7.0';
    public $apiVersion = '1';
    public $protocolVersion = '2024-11-05';
    public $oauth2Component = 'oauth2Server';
    public $resourceRoute = ['/cms/mcp'];
    public $restResourceRoute = ['/cms/rest-api'];
    public $toolProviders = [];
    public $tools = [];
    /**
     * Optional packages extend the API without depending on this package:
     * they add their classes to `Yii::$app->params[$paramsKey][<extension>]`
     * (inert when cms-mcp is not installed), keyed by a name a site can
     * switch off with null. Extensions: toolProviders, historySources,
     * historyLogDescribers, overviewContributors, personalLinkPatterns,
     * changeSets, pageTexts (see extensions()).
     */
    public $paramsKey = 'cmsMcp';
    /** @var array source name => config of a crm\HistorySourceInterface */
    public $historySources = [];
    /** @var array log type => config of a crm\HistoryLogDescriberInterface */
    public $historyLogDescribers = [];
    /** @var array name => config of a crm\OverviewContributorInterface */
    public $overviewContributors = [];
    /** @var array name => regular expression of a client's personal link, hidden in read results (crm\PersonalData::redactLinks()) */
    public $personalLinkPatterns = [];
    /** @var array name => config of a tools\ChangeSetsInterface: tools that change a draft of a set instead of the site when the call has change_set_id */
    public $changeSets = [];
    /** @var array name => config of a tools\PageTextsInterface: pages made of something else than description_full */
    public $pageTexts = [];
    private $_extensionObjects = [];
    public $permissionName = CmsManager::PERMISSION_ADMIN_ACCESS;
    public $toolPermissions = [];
    public $enableApiLogging = true;
    public $slowToolThresholdMs = 2000;
    public $slowToolThresholds = [
        'cms_company_list' => 500,
        'shop_product_list' => 500,
        'cms_content_property_list' => 500,
    ];
    private $_tools;
    /** @var object|null the OAuth access token of the tool being executed */
    private $_accessToken;

    /**
     * The OAuth access token of the tool running now (execute()), or null
     * outside a tool. Action tools read the client from it to mark what an
     * AI client prepared; arguments never carry it.
     */
    public function getCurrentAccessToken()
    {
        return $this->_accessToken;
    }

    /**
     * The name of the OAuth client running the current tool ("Claude Code
     * (skeeks)", "Codex"), or "" when unknown (an internal call, a token
     * without a client).
     */
    public function getCurrentClientName(): string
    {
        $token = $this->_accessToken;
        if (!$token || !is_object($token) || !method_exists($token, 'getClient') || !$token->client_id) {
            return '';
        }
        $client = $token->client;

        return $client ? trim((string)$client->name) : '';
    }

    /** @return McpToolInterface[] */
    public function getTools(): array
    {
        if ($this->_tools !== null) { return $this->_tools; }
        $result = [];
        foreach ($this->extensions('toolProviders') as $providerConfig) {
            $provider = \Yii::createObject($providerConfig);
            if (!$provider instanceof McpToolProviderInterface) {
                throw new InvalidConfigException('MCP provider must implement McpToolProviderInterface.');
            }
            foreach ($provider->getTools() as $tool) { $this->addTool($result, $tool); }
        }
        foreach ($this->tools as $toolConfig) { $this->addTool($result, \Yii::createObject($toolConfig)); }
        foreach ($this->extensionObjects('changeSets', ChangeSetsInterface::class) as $sets) {
            foreach ($sets->draftTools() as $name => $properties) {
                if (isset($result[$name])) { $result[$name] = new DraftTool($result[$name], $sets, $properties); }
            }
        }
        return $this->_tools = $result;
    }

    /**
     * Configs of an extension: this component's property, then the entries
     * packages added to Yii::$app->params[$paramsKey][$name]. A string key
     * replaces the same key; null or false switches an entry off.
     */
    public function extensions(string $name): array
    {
        $own = property_exists($this, $name) ? (array)$this->{$name} : [];
        $params = (\Yii::$app && isset(\Yii::$app->params[$this->paramsKey][$name])) ? (array)\Yii::$app->params[$this->paramsKey][$name] : [];
        return array_filter(array_merge($own, $params), static function ($config) { return $config !== null && $config !== false; });
    }

    /**
     * Instances of an extension, keyed as configured, checked against an interface.
     *
     * @return object[]
     */
    public function extensionObjects(string $name, string $interface): array
    {
        if (!isset($this->_extensionObjects[$name])) {
            $objects = [];
            foreach ($this->extensions($name) as $key => $config) {
                $object = \Yii::createObject($config);
                if (!$object instanceof $interface) {
                    throw new InvalidConfigException('MCP extension '.$name.'.'.$key.' must implement '.$interface.'.');
                }
                $objects[$key] = $object;
            }
            $this->_extensionObjects[$name] = $objects;
        }
        return $this->_extensionObjects[$name];
    }

    public function getTool(string $name): McpToolInterface
    {
        $tools = $this->getTools();
        if (!isset($tools[$name])) { throw new InvalidConfigException('Unknown MCP tool: '.$name); }
        return $tools[$name];
    }

    public function getToolSchemas(): array
    {
        $result = [];
        foreach ($this->getTools() as $tool) {
            $result[] = ['name' => $tool->getName(), 'description' => $tool->getDescription(), 'inputSchema' => $tool->getInputSchema()];
        }
        return $result;
    }

    public function getAuthorizedToolSchemas($accessToken, bool $includeScope = false): array
    {
        $result = [];
        foreach ($this->getTools() as $tool) {
            $requiredScope = $this->grantedScope($tool, $accessToken);
            if ($requiredScope === null) {
                continue;
            }
            if (!$this->canExecuteTool($tool)) {
                continue;
            }

            $schema = [
                'name' => $tool->getName(),
                'description' => $tool->getDescription(),
                'inputSchema' => $tool->getInputSchema(),
            ];
            if ($includeScope) {
                $schema['requiredScope'] = $requiredScope;
            }
            $result[] = $schema;
        }

        return $result;
    }

    public function getToolsRevision(array $schemas): string
    {
        usort($schemas, static function (array $left, array $right): int {
            return strcmp((string)($left['name'] ?? ''), (string)($right['name'] ?? ''));
        });

        return 'sha256:'.hash('sha256', Json::encode(
            $this->normalizeRevisionValue($schemas),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
    }

    public function getAuthorizedToolsMetadata($accessToken): array
    {
        $schemas = $this->getAuthorizedToolSchemas($accessToken, true);

        return [
            'api_version' => (string)$this->apiVersion,
            'server_version' => (string)$this->serverVersion,
            'tools_revision' => $this->getToolsRevision($schemas),
            'tools_count' => count($schemas),
            'tools' => $schemas,
        ];
    }

    /**
     * The scope that lets this key use the tool: '' — none is needed, null — the key has none. A tool may name several,
     * `cms.tree.write|cms.theme.write`: any of them opens it, and it checks the one of the very record by itself
     * (CmsRevisionService). Clients are always shown a single scope, the one this key has.
     */
    public function grantedScope(McpToolInterface $tool, $accessToken): ?string
    {
        $scopes = array_filter(explode('|', $tool->getRequiredScope()));
        foreach ($scopes as $scope) {
            if ($accessToken->hasScope($scope)) {
                return $scope;
            }
        }
        return $scopes ? null : '';
    }

    public function canExecuteTool(McpToolInterface $tool): bool
    {
        $permission = $this->toolPermissions[$tool->getName()] ?? $this->permissionName;
        if ($permission === null || $permission === '') { return true; }
        return !\Yii::$app->user->isGuest && \Yii::$app->user->can($permission);
    }

    public function executeTool(string $name, array $arguments, $accessToken, array $context = []): array
    {
        return $this->execute($this->getTool($name), $arguments, $accessToken, $context);
    }

    public function execute(McpToolInterface $tool, array $arguments, $accessToken, array $context = []): array
    {
        $transport = (string)($context['transport'] ?? 'internal');
        $category = $transport === 'rest'
            ? ApiLogService::CATEGORY_REST
            : ($transport === 'mcp' ? ApiLogService::CATEGORY_MCP : 'skeeks.cms.api.tool');
        $toolContext = array_merge($context, [
            'transport' => $transport,
            'tool' => $tool->getName(),
            'required_scope' => $tool->getRequiredScope(),
            'arguments' => ApiLogService::summarizeArguments($arguments),
            'oauth_client_id' => is_object($accessToken) && isset($accessToken->client_id) ? (int)$accessToken->client_id : null,
        ]);
        $previousContext = ApiLogService::pushContext($toolContext);
        $previousToken = $this->_accessToken;
        $this->_accessToken = $accessToken;
        // Who changes the texts of the site, for their history (skeeks/cms, revision\Revisions).
        $revisions = class_exists(\skeeks\cms\revision\Revisions::class) ? \skeeks\cms\revision\Revisions::instance() : null;
        $previousSource = $revisions ? $revisions->setContext(['api', $this->getCurrentClientName()]) : null;
        $startedAt = ApiLogService::startedAt();

        if ($this->enableApiLogging) {
            ApiLogService::info('tool.start', [], $category, true);
        }

        try {
            $requiredScope = $tool->getRequiredScope();
            if ($this->grantedScope($tool, $accessToken) === null) {
                throw new ForbiddenHttpException('Missing OAuth scope: '.$requiredScope);
            }
            if (!$this->canExecuteTool($tool)) {
                throw new ForbiddenHttpException('The authorized CMS user has no permission to execute this tool.');
            }

            // One check for every tool, those of other packages as well: a call meant for a draft never changes the site.
            ChangeSetArgument::assertSupported($tool, $arguments);

            $result = $tool->execute($arguments);
            if ($this->enableApiLogging) {
                $durationMs = ApiLogService::durationMs($startedAt);
                $finishContext = [
                    'duration_ms' => $durationMs,
                    'result' => ApiLogService::summarizeResult($result),
                ];
                ApiLogService::info('tool.finish', $finishContext, $category);
                $thresholdMs = isset($this->slowToolThresholds[$tool->getName()])
                    ? (int)$this->slowToolThresholds[$tool->getName()]
                    : (int)$this->slowToolThresholdMs;
                if ($durationMs >= $thresholdMs) {
                    ApiLogService::warning('tool.slow', array_merge($finishContext, [
                        'threshold_ms' => $thresholdMs,
                    ]), $category);
                }
            }
            return $result;
        } catch (\Throwable $e) {
            if ($this->enableApiLogging) {
                ApiLogService::error('tool.error', array_merge(
                    ['duration_ms' => ApiLogService::durationMs($startedAt)],
                    ApiLogService::exception($e)
                ), $category, true);
            }
            throw $e;
        } finally {
            $this->_accessToken = $previousToken;
            if ($revisions) { $revisions->setContext($previousSource); }
            ApiLogService::restoreContext($previousContext);
        }
    }

    protected function addTool(array &$result, $tool): void
    {
        if (!$tool instanceof McpToolInterface) { throw new InvalidConfigException('MCP tool must implement McpToolInterface.'); }
        if (isset($result[$tool->getName()])) { throw new InvalidConfigException('Duplicate MCP tool: '.$tool->getName()); }
        $result[$tool->getName()] = $tool;
    }

    private function normalizeRevisionValue($value)
    {
        if (!is_array($value)) {
            return $value;
        }

        if ($value !== [] && array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->normalizeRevisionValue($item);
        }

        return $value;
    }
}
