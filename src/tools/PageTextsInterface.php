<?php

namespace skeeks\cms\mcp\tools;

use skeeks\cms\models\CmsTree;

/**
 * Pages whose text is not description_full, brought by another package: params['cmsMcp']['pageTexts']['<name>'] = class.
 *
 * The package tells what such a page is made of, refuses a text nobody would see, and serves its own objects in cms_html_patch,
 * cms_revision_list and cms_revision_restore. Without a package the tools work as they are.
 */
interface PageTextsInterface
{
    /** Added to the answer of cms_tree_get. */
    public function describe(CmsTree $tree): array;

    /**
     * Before a section is saved by a tool of this package, with the new values already in it.
     *
     * @param string[] $changed names of the attributes this call changes
     * @throws \yii\base\UserException nothing is saved
     */
    public function assertWrite(CmsTree $tree, array $changed): void;

    /** @return array [object => ['patch' => bool, 'fields' => string[], 'description' => string]] */
    public function objects(): array;

    /** @return array [argument => JSON schema] what these objects are found by, besides id */
    public function arguments(): array;

    public function patch(array $arguments): array;

    public function revisionList(array $arguments): array;

    public function revisionRestore(array $arguments): array;
}
