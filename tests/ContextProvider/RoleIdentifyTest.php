<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace EzSystems\PlatformHttpCacheBundle\Tests\ContextProvider;

use eZ\Publish\API\Repository\LocationService;
use eZ\Publish\API\Repository\RoleService;
use eZ\Publish\API\Repository\UserService;
use eZ\Publish\API\Repository\Values\Content\ContentInfo;
use eZ\Publish\API\Repository\Values\User\Limitation;
use eZ\Publish\API\Repository\Values\User\Limitation\RoleLimitation;
use eZ\Publish\API\Repository\Values\User\Limitation\SubtreeLimitation;
use eZ\Publish\API\Repository\Values\User\User as APIUser;
use eZ\Publish\API\Repository\Values\User\UserReference;
use eZ\Publish\Core\Repository\Permission\PermissionResolver;
use eZ\Publish\Core\Repository\Repository;
use eZ\Publish\Core\Repository\Values\Content\Location;
use eZ\Publish\Core\Repository\Values\Content\VersionInfo;
use eZ\Publish\Core\Repository\Values\User\Policy;
use eZ\Publish\Core\Repository\Values\User\Role as RoleValue;
use eZ\Publish\Core\Repository\Values\User\UserRoleAssignment;
use EzSystems\PlatformHttpCacheBundle\ContextProvider\RoleIdentify;
use FOS\HttpCache\UserContext\UserContext;
use PHPUnit\Framework\TestCase;

/**
 * Class RoleIdentify test.
 */
class RoleIdentifyTest extends TestCase
{
    /**
     * @var \eZ\Publish\API\Repository\Repository|\PHPUnit_Framework_MockObject_MockObject
     */
    private $repositoryMock;

    /**
     * @var \eZ\Publish\API\Repository\RoleService|\PHPUnit_Framework_MockObject_MockObject
     */
    private $roleServiceMock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repositoryMock = $this
            ->getMockBuilder(Repository::class)
            ->disableOriginalConstructor()
            ->setMethods(['getRoleService', 'getLocationService', 'getPermissionResolver'])
            ->getMock();

        $this->roleServiceMock = $this->createMock(RoleService::class);

        $this->repositoryMock
            ->expects($this->any())
            ->method('getRoleService')
            ->willReturn($this->roleServiceMock);
    }

    public function testSetIdentity()
    {
        $user = $this->createMock(APIUser::class);
        $userReference = $this->createMock(UserReference::class);
        $userContext = new UserContext();

        $permissionResolver = $this->getPermissionResolverMock();
        $permissionResolver
            ->method('getCurrentUserReference')
            ->willReturn($userReference);

        $this->repositoryMock
            ->expects($this->any())
            ->method('getPermissionResolver')
            ->willReturn($permissionResolver);

        $userService = $this->getUserServiceMock();
        $userService
            ->method('loadUser')
            ->willReturn($user);

        $roleId1 = 123;
        $roleId2 = 456;
        $roleId3 = 789;
        $limitationForRole2 = $this->generateLimitationMock(
            [
                'limitationValues' => ['/1/2', '/1/2/43'],
            ]
        );
        $limitationForRole3 = $this->generateLimitationMock(
            [
                'limitationValues' => ['foo', 'bar'],
            ]
        );
        $returnedRoleAssignments = [
            $this->generateRoleAssignmentMock(
                [
                    'role' => $this->generateRoleMock(
                        [
                            'id' => $roleId1,
                        ]
                    ),
                ]
            ),
            $this->generateRoleAssignmentMock(
                [
                    'role' => $this->generateRoleMock(
                        [
                            'id' => $roleId2,
                        ]
                    ),
                    'limitation' => $limitationForRole2,
                ]
            ),
            $this->generateRoleAssignmentMock(
                [
                    'role' => $this->generateRoleMock(
                        [
                            'id' => $roleId3,
                        ]
                    ),
                    'limitation' => $limitationForRole3,
                ]
            ),
        ];

        $this->roleServiceMock
            ->expects($this->once())
            ->method('getRoleAssignmentsForUser')
            ->with($user, true)
            ->willReturn($returnedRoleAssignments);

        $this->assertSame([], $userContext->getParameters());
        $contextProvider = new RoleIdentify(
            $this->repositoryMock,
            $permissionResolver,
            $userService
        );
        $contextProvider->updateUserContext($userContext);
        $userContextParams = $userContext->getParameters();
        $this->assertArrayHasKey('roleIdList', $userContextParams);
        $this->assertSame([$roleId1, $roleId2, $roleId3], $userContextParams['roleIdList']);
        $this->assertArrayHasKey('roleLimitationList', $userContextParams);
        $limitationIdentifierForRole2 = \get_class($limitationForRole2);
        $limitationIdentifierForRole3 = \get_class($limitationForRole3);
        $this->assertSame(
            [
                "$roleId2-$limitationIdentifierForRole2" => ['/1/2', '/1/2/43'],
                "$roleId3-$limitationIdentifierForRole3" => ['foo', 'bar'],
            ],
            $userContextParams['roleLimitationList']
        );
    }

    public function policies()
    {
        return [
            'section' => [[['content', 'read', ['Section']]], false],
            'owner' => [[['content', 'read', ['Owner']]], true],
            'group' => [[['content', 'read', ['Section', 'Group']]], true],
            'owner of embedded content' => [[['content', 'read', ['Section']], ['content', 'view_embed', ['Owner']]], true],
            'owner, for editing only' => [[['content', 'edit', ['Owner']]], false],
            'owner beside unlimited' => [[['content', 'read', ['Owner']], ['content', 'read', []]], false],
            'owner beside everything' => [[['content', 'read', ['Owner']], ['*', '*', []]], false],
        ];
    }

    /**
     * @dataProvider policies
     */
    public function testUserInTheHash(array $policies, bool $expected): void
    {
        $list = [];
        foreach ($policies as list($module, $function, $identifiers)) {
            $limitations = [];
            foreach ($identifiers as $identifier) {
                $limitation = $this->createMock(Limitation::class);
                $limitation->method('getIdentifier')->willReturn($identifier);
                $limitations[] = $limitation;
            }
            $list[] = new Policy(['module' => $module, 'function' => $function, 'limitations' => $limitations]);
        }

        $parameters = $this->parametersFor([new UserRoleAssignment(['role' => new RoleValue(['id' => 5, 'policies' => $list])])]);

        $this->assertSame($expected ? 14 : null, $parameters['userId'] ?? null);
        $this->assertSame($expected ? [12] : null, $parameters['userGroupLocationIds'] ?? null);
        $this->assertSame([5], $parameters['roleIdList']);
        $this->assertSame([], $parameters['roleLimitationList']);
    }

    public function testGroupsOfTheUserInTheHash(): void
    {
        $limitation = $this->createMock(Limitation::class);
        $limitation->method('getIdentifier')->willReturn('Group');
        $policy = new Policy(['module' => 'content', 'function' => 'read', 'limitations' => [$limitation]]);
        $assignments = [new UserRoleAssignment(['role' => new RoleValue(['id' => 5, 'policies' => [$policy]])])];

        $parameters = $this->parametersFor($assignments, [45, 12]);

        $this->assertSame(14, $parameters['userId']);
        $this->assertSame([12, 45], $parameters['userGroupLocationIds']);
    }

    public function testRoleAssignedTwice(): void
    {
        $role = new RoleValue(['id' => 5, 'policies' => []]);
        $parameters = $this->parametersFor([
            new UserRoleAssignment(['role' => $role, 'limitation' => new SubtreeLimitation(['limitationValues' => ['/1/2/']])]),
            new UserRoleAssignment(['role' => $role, 'limitation' => new SubtreeLimitation(['limitationValues' => ['/1/5/']])]),
        ]);

        $this->assertSame(['5-Subtree' => ['/1/2/', '/1/5/']], $parameters['roleLimitationList']);
    }

    private function parametersFor(array $assignments, array $groups = [12]): array
    {
        $user = $this->createMock(APIUser::class);
        $user->method('getUserId')->willReturn(14);
        $user->method('getVersionInfo')->willReturn(new VersionInfo(['contentInfo' => new ContentInfo(['id' => 14])]));
        $locations = [];
        foreach ($groups as $group) {
            $locations[] = new Location(['parentLocationId' => $group]);
        }
        $locationService = $this->createMock(LocationService::class);
        $locationService->method('loadLocations')->willReturn($locations);
        $this->repositoryMock->method('getLocationService')->willReturn($locationService);
        $permissionResolver = $this->getPermissionResolverMock();
        $permissionResolver->method('getCurrentUserReference')->willReturn($this->createMock(UserReference::class));
        $this->repositoryMock->method('getPermissionResolver')->willReturn($permissionResolver);
        $userService = $this->getUserServiceMock();
        $userService->method('loadUser')->willReturn($user);
        $provider = new RoleIdentify($this->repositoryMock, $permissionResolver, $userService);
        $this->roleServiceMock->expects($this->once())->method('getRoleAssignmentsForUser')->willReturn($assignments);
        $context = new UserContext();
        $provider->updateUserContext($context);

        return $context->getParameters();
    }

    private function generateRoleAssignmentMock(array $properties = [])
    {
        return $this
            ->getMockBuilder(UserRoleAssignment::class)
            ->setConstructorArgs([$properties])
            ->getMockForAbstractClass();
    }

    private function generateRoleMock(array $properties = [])
    {
        return $this
            ->getMockBuilder(RoleValue::class)
            ->setConstructorArgs([$properties + ['policies' => []]])
            ->setMethods(null)
            ->getMock();
    }

    private function generateLimitationMock(array $properties = [])
    {
        $limitationMock = $this
            ->getMockBuilder(RoleLimitation::class)
            ->setConstructorArgs([$properties])
            ->getMockForAbstractClass();
        $limitationMock
            ->expects($this->any())
            ->method('getIdentifier')
            ->willReturn(\get_class($limitationMock));

        return $limitationMock;
    }

    protected function getPermissionResolverMock()
    {
        return $this
            ->getMockBuilder(PermissionResolver::class)
            ->setMethods(['getCurrentUserReference'])
            ->disableOriginalConstructor()
            ->getMock();
    }

    protected function getUserServiceMock()
    {
        return $this
            ->getMockBuilder(UserService::class)
            ->getMockForAbstractClass();
    }
}
