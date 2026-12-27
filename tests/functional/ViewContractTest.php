<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\functional;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, PreserveGlobalState, RunTestsInSeparateProcesses};
use Yii;
use yii2\extensions\user\AccountsModule;
use yii2\extensions\user\tests\provider\ViewContractProvider;
use yii2\extensions\user\tests\support\{FactorWebTestCase, PageMarkup, ViewContract};

use function array_column;
use function array_unique;
use function array_values;
use function sort;

/**
 * Functional tests for the view variables that the configuration guide promises for the pages of {@see AccountsModule}.
 *
 * {@see AdministrationDirectoryTest} checks what the administration pages receive.
 *
 * {@see ViewContractProvider} for test case data providers.
 */
#[Group('database')]
#[Group(YII_USER_TEST_DRIVER)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ViewContractTest extends FactorWebTestCase
{
    private const string VIEW = '@app/support/views/variables.php';

    public function testDeclareTheDocumentedVariablesInEveryTemplate(): void
    {
        $contract = ViewContract::documented();

        $documented = array_values(array_unique(array_column($contract, 'template')));

        sort($documented);

        self::assertSame(
            ViewContract::templates(),
            $documented,
            'The guide must list every packaged template.',
        );

        foreach ($contract as $page => ['template' => $template, 'variables' => $variables]) {
            self::assertSame(
                $variables,
                ViewContract::declared($template),
                "The template of '{$page}' must declare the documented variables.",
            );
        }
    }

    /**
     * @param string $option Module option that replaces the template.
     */
    #[DataProviderExternal(ViewContractProvider::class, 'guestPages')]
    public function testPassTheDocumentedVariablesToAGuest(string $page, string $option): void
    {
        $view = $option === 'views'
            ? [$page => self::VIEW]
            : self::VIEW;

        Yii::configure($this->module, [$option => $view]);

        $this
            ->app
            ->getUser()
            ->logout(false);

        self::assertSame(
            ViewContract::variables($page),
            self::received($this->page($page)),
            'The guide must list what the page receives.',
        );
    }

    #[DataProviderExternal(ViewContractProvider::class, 'enrolledPages')]
    public function testPassTheDocumentedVariablesToAnEnrolledAccount(string $page): void
    {
        $this->module->views = [$page => self::VIEW];

        $this->enroll();

        self::assertSame(
            ViewContract::variables($page),
            self::received($this->page($page)),
            'The guide must list what the page receives.',
        );
    }

    #[DataProviderExternal(ViewContractProvider::class, 'ownerPages')]
    public function testPassTheDocumentedVariablesToASignedInAccount(string $page): void
    {
        $this->module->views = [$page => self::VIEW];

        self::assertSame(
            ViewContract::variables($page),
            self::received($this->page($page)),
            'The guide must list what the page receives.',
        );
    }

    public function testPassTheDocumentedVariablesToTheChallenge(): void
    {
        $this->module->views = ['challenge' => self::VIEW];

        $this->enroll();
        $this->passwordStep();

        self::assertSame(
            ViewContract::variables('challenge'),
            self::received($this->page('challenge')),
            'The guide must list what the page receives.',
        );
    }

    public function testPassTheDocumentedVariablesToTheLayout(): void
    {
        $this->module->viewLayout = self::VIEW;

        self::assertSame(
            ['content', 'homeUrl', 'title'],
            self::received($this->page('security')),
            'The layout must receive the documented variables.',
        );
    }

    public function testPassTheDocumentedVariablesToTheRecoveryCodes(): void
    {
        $this->module->views = ['recovery-codes' => self::VIEW];

        ['seed' => $seed] = $this->enroll();

        $this->clock->timestamp += 30;

        $markup = $this->page(
            'codes',
            [
                'password' => self::PASSWORD,
                'code' => $this->clock->code($seed),
            ],
        );

        self::assertSame(
            ViewContract::variables('recovery-codes'),
            self::received($markup),
            'The guide must list what the page receives.',
        );
    }

    /**
     * Returns the variables that the replacement view lists.
     *
     * @return list<string> Names in alphabetical order.
     */
    private static function received(string $markup): array
    {
        return PageMarkup::texts($markup, '//li');
    }
}
