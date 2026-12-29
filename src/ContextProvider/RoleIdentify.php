<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace EzSystems\PlatformHttpCacheBundle\ContextProvider;

use eZ\Publish\API\Repository\PermissionResolver;
use eZ\Publish\API\Repository\Repository;
use eZ\Publish\API\Repository\UserService;
use eZ\Publish\API\Repository\Values\User\Limitation;
use FOS\HttpCache\UserContext\ContextProvider;
use FOS\HttpCache\UserContext\UserContext;

/**
 * Identity definer based on current user role ids and role limitations.
 *
 * This will make sure user context hash is unique for all users that share same rights.
 *
 * Users who read or embed content by a policy limited to Owner or Group have a hash of their own, as such a policy
 * depends on who the user is. If something else in a page varies by user, this could be done with own vary by header
 * logic to be able to vary by session id.
 */
class RoleIdentify implements ContextProvider
{
    /** @var \eZ\Publish\Core\Repository\Repository */
    protected $repository;

    /** @var \eZ\Publish\API\Repository\PermissionResolver */
    private $permissionResolver;

    /** @var \eZ\Publish\API\Repository\UserService */
    private $userService;

    public function __construct(
        Repository $repository,
        PermissionResolver $permissionResolver,
        UserService $userService
    ) {
        $this->repository = $repository;
        $this->permissionResolver = $permissionResolver;
        $this->userService = $userService;
    }

    public function updateUserContext(UserContext $context)
    {
        $user = $this->userService->loadUser(
            $this->permissionResolver->getCurrentUserReference()->getUserId()
        );

        /** @var \eZ\Publish\API\Repository\Values\User\RoleAssignment[] $roleAssignments */
        $roleAssignments = $this->repository->sudo(
            function (Repository $repository) use ($user) {
                return $repository->getRoleService()->getRoleAssignmentsForUser($user, true);
            }
        );

        $roleIds = [];
        $limitationValues = [];
        // By function: 'view_embed' decides which contents show inside others
        $unlimited = ['read' => false, 'view_embed' => false];
        $dependsOnUser = ['read' => false, 'view_embed' => false];
        /** @var \eZ\Publish\API\Repository\Values\User\UserRoleAssignment $roleAssignment */
        foreach ($roleAssignments as $roleAssignment) {
            $role = $roleAssignment->getRole();
            $roleId = $role->id;
            $roleIds[] = $roleId;
            $limitation = $roleAssignment->getRoleLimitation();
            // If a limitation is present, store the limitation values by roleId
            if ($limitation !== null) {
                $limitationValuesKey = sprintf('%s-%s', $roleId, $limitation->getIdentifier());
                // The same role can be assigned several times, each time with other values
                $limitationValues[$limitationValuesKey] = $limitationValues[$limitationValuesKey] ?? [];
                foreach ($limitation->limitationValues as $value) {
                    $limitationValues[$limitationValuesKey][] = $value;
                }
            }

            foreach ($role->getPolicies() as $policy) {
                if (!\in_array($policy->module, ['content', '*'], true)) {
                    continue;
                }

                $limited = false;
                $policyDependsOnUser = false;
                foreach ($policy->getLimitations() as $policyLimitation) {
                    $limited = true;
                    if (\in_array($policyLimitation->getIdentifier(), [Limitation::OWNER, Limitation::USERGROUP], true)) {
                        $policyDependsOnUser = true;
                    }
                }

                foreach (array_keys($unlimited) as $function) {
                    if (\in_array($policy->function, [$function, '*'], true)) {
                        $unlimited[$function] = $unlimited[$function] || ($limitation === null && !$limited);
                        $dependsOnUser[$function] = $dependsOnUser[$function] || $policyDependsOnUser;
                    }
                }
            }
        }

        $context->addParameter('roleIdList', $roleIds);
        $context->addParameter('roleLimitationList', $limitationValues);

        if (($dependsOnUser['read'] && !$unlimited['read']) || ($dependsOnUser['view_embed'] && !$unlimited['view_embed'])) {
            $context->addParameter('userId', $user->getUserId());

            // The same comparison as in the limitation 'Group': the parents of the user's locations
            $locations = $this->repository->sudo(
                function (Repository $repository) use ($user) {
                    return $repository->getLocationService()->loadLocations($user->getVersionInfo()->getContentInfo());
                }
            );
            $groupLocationIds = [];
            foreach ($locations as $location) {
                $groupLocationIds[] = (int)$location->parentLocationId;
            }
            sort($groupLocationIds);
            $context->addParameter('userGroupLocationIds', $groupLocationIds);
        }
    }
}
