<?php

declare(strict_types=1);

namespace yii2\extensions\user\session;

use UIAwesome\Html\Form\{Button, InputEmail, InputPassword, InputText};
use UIAwesome\Html\Form\Values\ButtonType;
use UIAwesome\Html\Phrasing\Label;
use Yii;
use yii\helpers\Html;

use function gmdate;

/**
 * Shared accessible controls for the module's server-rendered account forms.
 */
final class AccountForm
{
    /**
     * Renders a single pasteable code field, preserving leading zeroes.
     *
     * @param bool $recovery Whether to require the printed recovery-code format instead of six digits.
     */
    public static function code(bool $recovery = false): string
    {
        $field = InputText::tag()
            ->name('code')
            ->id('account-code')
            ->autocomplete('one-time-code')
            ->addAttribute('autocapitalize', 'off')
            ->spellcheck(false)
            ->required(true);

        if (!$recovery) {
            $field = $field->maxlength(6)->pattern('[0-9]{6}')->addAttribute('inputmode', 'numeric');
        }

        return self::field(
            'account-code',
            $recovery ? Yii::t('app', 'Recovery code') : Yii::t('app', 'Six-digit code'),
            $field->render(),
        );
    }

    /**
     * Renders an email field with a localized label.
     *
     * @param string $label Localized plain text for the control.
     */
    public static function email(string $label): string
    {
        return self::field(
            'account-email',
            $label,
            InputEmail::tag()
                ->id('account-email')
                ->name('email')
                ->autocomplete('email')
                ->maxlength(254)
                ->required(true)
                ->render(),
        );
    }

    /**
     * Renders the label and input of a single field.
     *
     * @param string $id Input ID to associate with the label.
     * @param string $label Localized plain text for the control.
     * @param string $markup Escaped input markup from the HTML component.
     */
    public static function field(string $id, string $label, string $markup): string
    {
        return Html::tag(
            'div',
            Label::tag()->for($id)->content($label)->render() . $markup,
            ['class' => 'ua-field'],
        );
    }

    /**
     * Renders an autofocus message for a submission result.
     *
     * @param string $text Localized plain text.
     * @param bool $error Whether to announce an error.
     */
    public static function notice(string $text, bool $error = false): string
    {
        return Html::tag(
            'p',
            Html::encode($text),
            [
                'class' => $error ? 'ua-feedback' : 'ua-receipt',
                'role' => $error ? 'alert' : 'status',
                'tabindex' => -1,
                'autofocus' => true,
            ],
        );
    }

    /**
     * Creates a blank password field with the appropriate password manager hint.
     *
     * @param bool $new Whether to request a new password instead of the current password.
     */
    public static function password(bool $new = false): string
    {
        return self::field(
            'account-password',
            $new ? Yii::t('app', 'New password') : Yii::t('app', 'Current password'),
            InputPassword::tag()
                ->id('account-password')
                ->name('password')
                ->autocomplete($new ? 'new-password' : 'current-password')
                ->required(true)
                ->render(),
        );
    }

    /**
     * Renders the primary submit control.
     *
     * @param string $label Localized plain text for the control.
     */
    public static function submit(string $label): string
    {
        return Button::tag()->type(ButtonType::SUBMIT)->class('ua-submit')->content($label)->render();
    }

    /**
     * Renders a stored time in the application's time zone and locale.
     *
     * @param int|null $time Unix time, or `null` when it is unknown.
     * @param string $missing Localized plain text for an unknown time.
     */
    public static function time(int|null $time, string $missing): string
    {
        return $time === null
            ? Html::encode($missing)
            : Html::tag(
                'time',
                Html::encode(Yii::$app->getFormatter()->asDatetime($time, 'short')),
                ['datetime' => gmdate('Y-m-d\TH:i:s\Z', $time)],
            );
    }
}
