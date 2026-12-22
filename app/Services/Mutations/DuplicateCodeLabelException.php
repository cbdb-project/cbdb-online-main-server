<?php

namespace App\Services\Mutations;

/**
 * 代碼表新增時，`duplicate_label_fields` 登記的名稱欄與既有列（異體字歸一後）相同。
 *
 * 在交易內、鎖住全表之後才判定（見 CodeTableCreateHandler::findDuplicateLabel()），
 * 以專屬例外讓交易回滾、由 handler 轉成 409。
 */
class DuplicateCodeLabelException extends \RuntimeException {
    /** @param array<string,mixed> $existingPk */
    public function __construct(public readonly string $column, public readonly array $existingPk) {
        parent::__construct($column . ' 已有同名記錄');
    }
}
