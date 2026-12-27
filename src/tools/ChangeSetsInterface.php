<?php

namespace skeeks\cms\mcp\tools;

/**
 * Change sets of a site, brought by another package: params['cmsMcp']['changeSets']['<name>'] = class.
 *
 * The tools named here are the ones of this package. With change_set_id in a call they do not run at all, execute() of the set does.
 */
interface ChangeSetsInterface
{
    /** @return array [tool name => [argument => JSON schema]]; change_set_id must be among the arguments */
    public function draftTools(): array;

    /** Changes the draft of the set, never the site. A field a set does not take is a refusal of the whole call. */
    public function execute(string $tool, array $arguments): array;
}
