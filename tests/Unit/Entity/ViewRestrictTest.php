<?php

declare(strict_types=1);

namespace Fraym\Tests\Unit\Entity;

use Fraym\BaseObject\{BaseView, CMSVC};
use Fraym\Container;
use Fraym\Entity\{Rights, TableEntity};
use Fraym\Enum\ActEnum;
use Fraym\Interface\Response;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** viewRestrict must hide a single record from every kind of request, not only from the HTML page */
final class ViewRestrictTest extends TestCase
{
    /** @dataProvider singleRecordActs */
    public function testRestrictedRecordIsNotReturned(ActEnum $act): void
    {
        self::assertNull($this->createEntity()->view($act, 7));
    }

    public static function singleRecordActs(): array
    {
        return [
            'view' => [ActEnum::view],
            'edit' => [ActEnum::edit],
            'add with an id in the request' => [ActEnum::add],
        ];
    }

    protected function setUp(): void
    {
        $_ENV['GLOBALTIMERDRAWREPORT'] = false;
        $_COOKIE['locale'] = 'EN';

        Container::bind('db', new class () {
            public object $dbType;

            public function __construct()
            {
                $this->dbType = new class () {
                    public function quoteIdentifier(string $name): string
                    {
                        return $name;
                    }
                };
            }

            public function select(): array
            {
                return ['id' => 7, 'owner_id' => 2];
            }

            /** The record exists, but the restriction filters it out */
            public function query(): false
            {
                return false;
            }
        });
    }

    private function createEntity(): TableEntity
    {
        $view = new class () extends BaseView {
            public function Response(): ?Response
            {
                return null;
            }
        };
        $view->CMSVC = (new ReflectionClass(CMSVC::class))->newInstanceWithoutConstructor();
        $view->entity = new TableEntity('secret', 'secret', []);
        $view->viewRights = new Rights(viewRight: true, addRight: true, changeRight: true, deleteRight: true, viewRestrict: 'owner_id = 1');
        $view->viewRights->entity = $view->entity;

        return $view->entity;
    }
}
