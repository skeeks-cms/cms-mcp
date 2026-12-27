<?php

namespace skeeks\cms\mcp\tools;

/** A tool of the site that can also change a draft of a change set: by the argument change_set_id. */
class DraftTool implements McpToolInterface
{
    private $tool;
    private $sets;
    private $properties;

    public function __construct(McpToolInterface $tool, ChangeSetsInterface $sets, array $properties)
    {
        $this->tool = $tool;
        $this->sets = $sets;
        $this->properties = $properties;
    }

    public function getName(): string { return $this->tool->getName(); }
    public function getDescription(): string { return $this->tool->getDescription(); }
    public function getRequiredScope(): string { return $this->tool->getRequiredScope(); }

    public function getInputSchema(): array
    {
        $schema = $this->tool->getInputSchema();
        $schema['properties'] = (array)($schema['properties'] ?? []) + $this->properties;

        return $schema;
    }

    public function execute(array $arguments): array
    {
        return array_key_exists(ChangeSetArgument::NAME, $arguments) ? $this->sets->execute($this->getName(), $arguments) : $this->tool->execute($arguments);
    }
}
