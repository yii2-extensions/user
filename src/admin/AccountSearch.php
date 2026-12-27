<?php

declare(strict_types=1);

namespace yii2\extensions\user\admin;

use Yii;
use yii\base\Model;
use yii2\extensions\user\registration\AccountRecord;

use function array_column;
use function array_filter;
use function is_array;
use function is_string;

/**
 * Holds the filters of the staff directory. Load it from the query parameters and pass it to
 * {@see Administration::search()}.
 *
 * The form name is empty, so the parameters are `username`, `email`, `status` and `role`.
 */
final class AccountSearch extends Model
{
    /**
     * Part of the email address.
     */
    public string $email = '';
    /**
     * Name of a role assigned directly to the account. Requires an authorization manager.
     */
    public string $role = '';
    /**
     * Value of an {@see AccountStatus} case.
     */
    public string $status = '';
    /**
     * Part of the username.
     */
    public string $username = '';

    /**
     * Returns the labels of the filters and of the other sortable columns.
     *
     * @return array<string, string> Localized labels keyed by attribute or column name.
     */
    public function attributeLabels(): array
    {
        return [
            ...AccountRecord::instance()->attributeLabels(),
            'role' => Yii::t('app', 'Role'),
            'status' => Yii::t('app', 'Status'),
        ];
    }

    /**
     * Keeps the query parameters short, without a model prefix.
     */
    public function formName(): string
    {
        return '';
    }

    /**
     * Assigns the filters of a request. Values that are not text and other parameters, such as the page, are ignored.
     *
     * @param array<array-key, mixed> $data Query parameters.
     * @param string|null $formName Parameter that groups the filters, or `null` for {@see formName()}.
     *
     * @return bool Whether the request holds at least one text parameter.
     */
    public function load($data, $formName = null): bool
    {
        $scope = $formName ?? $this->formName();
        $values = $scope === '' ? $data : ($data[$scope] ?? null);

        return is_array($values) && parent::load(array_filter($values, is_string(...)), '');
    }

    /**
     * Returns the canonical form and the limits of every filter.
     *
     * @return list<array<array-key, mixed>> Validation rules.
     */
    public function rules(): array
    {
        return [
            [['username', 'email', 'status', 'role'], 'trim'],
            [['username', 'email'], 'filter', 'filter' => strtolower(...)],
            ['username', 'string', 'max' => 32],
            ['email', 'string', 'max' => 254],
            ['role', 'string', 'max' => 255],
            ['status', 'in', 'range' => array_column(AccountStatus::cases(), 'value')],
        ];
    }
}
