<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\API;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\User;
use App\Repository\TimesheetRepository;
use App\Timesheet\DateTimeFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
class TimesheetFilterAccessTest extends APIControllerBaseTestCase
{
    private const DATE_FORMAT_HTML5 = 'Y-m-d\TH:i:s';

    private ?User $teamleadA = null;
    private ?User $teamleadB = null;
    private ?User $memberA = null;
    private ?User $memberB = null;
    private ?User $regularUser = null;
    private ?Team $teamA = null;
    private ?Team $teamB = null;
    private ?Customer $customerA = null;
    private ?Customer $customerB = null;
    private ?Project $projectA = null;
    private ?Project $projectB = null;
    private ?Activity $activityA = null;
    private ?Activity $activityB = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupTestData();
    }

    private function setupTestData(): void
    {
        $em = $this->getEntityManager();

        $this->teamleadA = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $this->memberA = $this->getUserByRole(User::ROLE_USER);

        $this->teamA = new Team('Team A');
        $this->teamA->addTeamlead($this->teamleadA);
        $this->teamA->addUser($this->memberA);
        $em->persist($this->teamA);

        $this->teamleadB = $this->createNewUser('teamlead_b', User::ROLE_TEAMLEAD);
        $this->memberB = $this->createNewUser('member_b', User::ROLE_USER);

        $this->teamB = new Team('Team B');
        $this->teamB->addTeamlead($this->teamleadB);
        $this->teamB->addUser($this->memberB);
        $em->persist($this->teamB);

        $this->regularUser = $this->createNewUser('regular_user', User::ROLE_USER);

        $this->customerA = new Customer('Customer A');
        $this->customerA->setCountry('DE');
        $this->customerA->setTimezone('Europe/Berlin');
        $em->persist($this->customerA);

        $this->customerB = new Customer('Customer B');
        $this->customerB->setCountry('DE');
        $this->customerB->setTimezone('Europe/Berlin');
        $em->persist($this->customerB);

        $this->projectA = new Project();
        $this->projectA->setName('Project A');
        $this->projectA->setCustomer($this->customerA);
        $em->persist($this->projectA);

        $this->projectB = new Project();
        $this->projectB->setName('Project B');
        $this->projectB->setCustomer($this->customerB);
        $em->persist($this->projectB);

        $this->activityA = new Activity();
        $this->activityA->setName('Activity A');
        $this->activityA->setProject($this->projectA);
        $em->persist($this->activityA);

        $this->activityB = new Activity();
        $this->activityB->setName('Activity B');
        $this->activityB->setProject($this->projectB);
        $em->persist($this->activityB);

        $em->flush();
    }

    private function createNewUser(string $username, string $role): User
    {
        $em = $this->getEntityManager();

        $user = new User();
        $user->setUsername($username);
        $user->setEmail($username . '@example.com');
        $user->setEnabled(true);
        $user->addRole($role);
        $user->setPassword('$2y$13$abcdefghijklmnopqrstuvwxyz');
        $user->setApiToken('api_token_' . $username);

        $em->persist($user);

        return $user;
    }

    private function getEntityManager(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }

    private function getClientForUser(User $user)
    {
        return static::createClient([], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $user->getApiToken(),
        ]);
    }

    private function createTimesheet(
        User $user,
        Project $project,
        Activity $activity,
        \DateTimeInterface $begin,
        \DateTimeInterface $end,
        bool $billable = true,
        bool $exported = false
    ): Timesheet {
        $em = $this->getEntityManager();

        $timesheet = new Timesheet();
        $timesheet->setUser($user);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);
        $timesheet->setBegin($begin);
        $timesheet->setEnd($end);
        $timesheet->setDuration($end->getTimestamp() - $begin->getTimestamp());
        $timesheet->setBillable($billable);
        $timesheet->setExported($exported);
        $timesheet->setDescription('Test timesheet for ' . $user->getUsername());

        $em->persist($timesheet);
        $em->flush();

        return $timesheet;
    }

    private function getApiResults($client, array $query = []): array
    {
        $queryString = http_build_query($query);
        $url = '/api/timesheets' . ($queryString ? '?' . $queryString : '');
        $this->request($client, $url, 'GET');

        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);

        return $result;
    }

    private function getResultIds(array $results): array
    {
        return array_column($results, 'id');
    }

    public function testRegularUserCanOnlySeeOwnRecords(): void
    {
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin, $end);
        $this->createTimesheet($this->memberA, $this->projectA, $this->activityA, $begin, $end);
        $this->createTimesheet($this->memberB, $this->projectB, $this->activityB, $begin, $end);

        $client = $this->getClientForUser($this->regularUser);
        $results = $this->getApiResults($client);

        self::assertCount(1, $results);
        self::assertEquals($this->regularUser->getId(), $results[0]['user']);
    }

    public function testRegularUserCannotSeeOtherUsersRecordsViaUserFilter(): void
    {
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $ownTimesheet = $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin, $end);
        $this->createTimesheet($this->memberA, $this->projectA, $this->activityA, $begin, $end);

        $client = $this->getClientForUser($this->regularUser);

        $results = $this->getApiResults($client, ['user' => $this->memberA->getId()]);
        self::assertEmpty($results);

        $results = $this->getApiResults($client, ['users' => [$this->memberA->getId()]]);
        self::assertEmpty($results);

        $results = $this->getApiResults($client, ['user' => 'all']);
        self::assertCount(1, $results);
        self::assertEquals($ownTimesheet->getId(), $results[0]['id']);
    }

    public function testRegularUserWithProjectFilterOnlySeesOwnRecords(): void
    {
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin, $end);
        $this->createTimesheet($this->memberA, $this->projectA, $this->activityA, $begin, $end);

        $client = $this->getClientForUser($this->regularUser);
        $results = $this->getApiResults($client, ['project' => $this->projectA->getId()]);

        self::assertCount(1, $results);
        self::assertEquals($this->regularUser->getId(), $results[0]['user']);
    }

    public function testAdminCanFilterByOtherUsers(): void
    {
        $admin = $this->getUserByRole(User::ROLE_ADMIN);
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $this->createTimesheet($this->memberA, $this->projectA, $this->activityA, $begin, $end);
        $this->createTimesheet($this->memberB, $this->projectB, $this->activityB, $begin, $end);

        $client = $this->getClientForUser($admin);

        $results = $this->getApiResults($client, ['user' => $this->memberA->getId()]);
        self::assertCount(1, $results);
        self::assertEquals($this->memberA->getId(), $results[0]['user']);

        $results = $this->getApiResults($client, ['user' => $this->memberB->getId()]);
        self::assertCount(1, $results);
        self::assertEquals($this->memberB->getId(), $results[0]['user']);

        $results = $this->getApiResults($client, ['user' => 'all']);
        self::assertCount(2, $results);
    }

    public function testSuperAdminCanFilterByAllUsers(): void
    {
        $superAdmin = $this->getUserByRole(User::ROLE_SUPER_ADMIN);
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $this->createTimesheet($this->memberA, $this->projectA, $this->activityA, $begin, $end);
        $this->createTimesheet($this->memberB, $this->projectB, $this->activityB, $begin, $end);

        $client = $this->getClientForUser($superAdmin);

        $results = $this->getApiResults($client, ['user' => 'all']);
        self::assertCount(2, $results);
    }

    public function testTeamleadCanOnlySeeOwnTeamMembers(): void
    {
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $this->createTimesheet($this->memberA, $this->projectA, $this->activityA, $begin, $end);
        $this->createTimesheet($this->memberB, $this->projectB, $this->activityB, $begin, $end);

        $client = $this->getClientForUser($this->teamleadA);

        $results = $this->getApiResults($client, ['user' => $this->memberA->getId()]);
        self::assertCount(1, $results);
        self::assertEquals($this->memberA->getId(), $results[0]['user']);

        $results = $this->getApiResults($client, ['user' => $this->memberB->getId()]);
        self::assertEmpty($results);

        $results = $this->getApiResults($client, ['user' => 'all']);
        self::assertCount(1, $results);
        self::assertEquals($this->memberA->getId(), $results[0]['user']);
    }

    public function testTeamleadWithProjectFilterOnlySeesTeamMembers(): void
    {
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $this->createTimesheet($this->memberA, $this->projectA, $this->activityA, $begin, $end);
        $this->createTimesheet($this->memberB, $this->projectA, $this->activityA, $begin, $end);

        $client = $this->getClientForUser($this->teamleadA);
        $results = $this->getApiResults($client, ['project' => $this->projectA->getId()]);

        self::assertCount(1, $results);
        self::assertEquals($this->memberA->getId(), $results[0]['user']);
    }

    public function testTeamleadBCannotSeeTeamAMembers(): void
    {
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $this->createTimesheet($this->memberA, $this->projectA, $this->activityA, $begin, $end);

        $client = $this->getClientForUser($this->teamleadB);
        $results = $this->getApiResults($client, ['user' => $this->memberA->getId()]);

        self::assertEmpty($results);
    }

    public function testBeginFilterIncludesExactBoundary(): void
    {
        $factory = DateTimeFactory::createByUser($this->regularUser);
        $baseDate = $factory->createDateTime('2024-01-15 10:00:00');

        $begin1 = (clone $baseDate)->modify('-2 hours');
        $end1 = (clone $baseDate)->modify('-1 hour');
        $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin1, $end1);

        $begin2 = (clone $baseDate)->modify('+1 hour');
        $end2 = (clone $baseDate)->modify('+2 hours');
        $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin2, $end2);

        $client = $this->getClientForUser($this->regularUser);

        $results = $this->getApiResults($client, ['begin' => $begin2->format(self::DATE_FORMAT_HTML5)]);
        self::assertCount(1, $results);
        self::assertEquals($begin2->format('Y-m-d H:i'), (new \DateTime($results[0]['begin']))->format('Y-m-d H:i'));

        $results = $this->getApiResults($client, ['begin' => $begin1->format(self::DATE_FORMAT_HTML5)]);
        self::assertCount(2, $results);
    }

    public function testEndFilterIncludesExactBoundary(): void
    {
        $factory = DateTimeFactory::createByUser($this->regularUser);
        $baseDate = $factory->createDateTime('2024-01-15 12:00:00');

        $begin1 = (clone $baseDate)->modify('-3 hours');
        $end1 = (clone $baseDate)->modify('-2 hours');
        $ts1 = $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin1, $end1);

        $begin2 = (clone $baseDate)->modify('-1 hour');
        $end2 = clone $baseDate;
        $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin2, $end2);

        $client = $this->getClientForUser($this->regularUser);

        $results = $this->getApiResults($client, ['end' => $end1->format(self::DATE_FORMAT_HTML5)]);
        self::assertCount(2, $results);

        $queryDate = (clone $end1)->modify('-1 second');
        $results = $this->getApiResults($client, ['end' => $queryDate->format(self::DATE_FORMAT_HTML5)]);
        self::assertCount(1, $results);
        self::assertEquals($ts1->getId(), $results[0]['id']);
    }

    public function testBeginEndCombinationFiltersCorrectly(): void
    {
        $factory = DateTimeFactory::createByUser($this->regularUser);
        $baseDate = $factory->createDateTime('2024-01-15 12:00:00');

        $beginBefore = (clone $baseDate)->modify('-3 hours');
        $endBefore = (clone $baseDate)->modify('-2 hours');
        $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $beginBefore, $endBefore);

        $beginWithin = (clone $baseDate)->modify('-1 hour');
        $endWithin = (clone $baseDate)->modify('+1 hour');
        $tsWithin = $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $beginWithin, $endWithin);

        $beginAfter = (clone $baseDate)->modify('+2 hours');
        $endAfter = (clone $baseDate)->modify('+3 hours');
        $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $beginAfter, $endAfter);

        $client = $this->getClientForUser($this->regularUser);

        $results = $this->getApiResults($client, [
            'begin' => $beginWithin->format(self::DATE_FORMAT_HTML5),
            'end' => $endWithin->format(self::DATE_FORMAT_HTML5),
        ]);

        self::assertCount(1, $results);
        self::assertEquals($tsWithin->getId(), $results[0]['id']);
    }

    public function testBillableFilter(): void
    {
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $billableTs = $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin, $end, true, false);
        $nonBillableTs = $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin, $end, false, false);

        $client = $this->getClientForUser($this->regularUser);

        $results = $this->getApiResults($client, ['billable' => 1]);
        self::assertCount(1, $results);
        self::assertEquals($billableTs->getId(), $results[0]['id']);
        self::assertTrue($results[0]['billable']);

        $results = $this->getApiResults($client, ['billable' => 0]);
        self::assertCount(1, $results);
        self::assertEquals($nonBillableTs->getId(), $results[0]['id']);
        self::assertFalse($results[0]['billable']);

        $results = $this->getApiResults($client);
        self::assertCount(2, $results);
    }

    public function testExportedFilter(): void
    {
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $exportedTs = $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin, $end, true, true);
        $nonExportedTs = $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin, $end, true, false);

        $client = $this->getClientForUser($this->regularUser);

        $results = $this->getApiResults($client, ['exported' => 1]);
        self::assertCount(1, $results);
        self::assertEquals($exportedTs->getId(), $results[0]['id']);
        self::assertTrue($results[0]['exported']);

        $results = $this->getApiResults($client, ['exported' => 0]);
        self::assertCount(1, $results);
        self::assertEquals($nonExportedTs->getId(), $results[0]['id']);
        self::assertFalse($results[0]['exported']);

        $results = $this->getApiResults($client);
        self::assertCount(2, $results);
    }

    public function testBillableAndExportedCombination(): void
    {
        $em = $this->getEntityManager();
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $billableExported = $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin, $end, true, true);
        $billableNotExported = $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin, $end, true, false);
        $nonBillableExported = $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin, $end, false, true);
        $nonBillableNotExported = $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin, $end, false, false);

        $repo = $em->getRepository(Timesheet::class);

        $client = $this->getClientForUser($this->regularUser);

        $results = $this->getApiResults($client, ['billable' => 1, 'exported' => 1]);
        $dbCount = $repo->count(['user' => $this->regularUser, 'billable' => true, 'exported' => true]);
        self::assertCount($dbCount, $results);
        self::assertEquals($billableExported->getId(), $results[0]['id']);

        $results = $this->getApiResults($client, ['billable' => 1, 'exported' => 0]);
        $dbCount = $repo->count(['user' => $this->regularUser, 'billable' => true, 'exported' => false]);
        self::assertCount($dbCount, $results);
        self::assertEquals($billableNotExported->getId(), $results[0]['id']);

        $results = $this->getApiResults($client, ['billable' => 0, 'exported' => 1]);
        $dbCount = $repo->count(['user' => $this->regularUser, 'billable' => false, 'exported' => true]);
        self::assertCount($dbCount, $results);
        self::assertEquals($nonBillableExported->getId(), $results[0]['id']);

        $results = $this->getApiResults($client, ['billable' => 0, 'exported' => 0]);
        $dbCount = $repo->count(['user' => $this->regularUser, 'billable' => false, 'exported' => false]);
        self::assertCount($dbCount, $results);
        self::assertEquals($nonBillableNotExported->getId(), $results[0]['id']);
    }

    public function testCombinationOfAllFiltersWithAccessControl(): void
    {
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin, $end, true, false);
        $this->createTimesheet($this->regularUser, $this->projectB, $this->activityB, $begin, $end, false, true);
        $this->createTimesheet($this->memberA, $this->projectA, $this->activityA, $begin, $end, true, false);
        $this->createTimesheet($this->memberB, $this->projectB, $this->activityB, $begin, $end, false, true);

        $client = $this->getClientForUser($this->regularUser);

        $results = $this->getApiResults($client, [
            'project' => $this->projectA->getId(),
            'billable' => 1,
            'exported' => 0,
        ]);

        self::assertCount(1, $results);
        self::assertEquals($this->regularUser->getId(), $results[0]['user']);
        self::assertEquals($this->projectA->getId(), $results[0]['project']);
        self::assertTrue($results[0]['billable']);
        self::assertFalse($results[0]['exported']);
    }

    public function testCustomerFilterRespectsAccessControl(): void
    {
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin, $end);
        $this->createTimesheet($this->memberA, $this->projectA, $this->activityA, $begin, $end);

        $client = $this->getClientForUser($this->regularUser);
        $results = $this->getApiResults($client, ['customer' => $this->customerA->getId()]);

        self::assertCount(1, $results);
        self::assertEquals($this->regularUser->getId(), $results[0]['user']);
    }

    public function testActivityFilterRespectsAccessControl(): void
    {
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $begin, $end);
        $this->createTimesheet($this->memberA, $this->projectA, $this->activityA, $begin, $end);

        $client = $this->getClientForUser($this->regularUser);
        $results = $this->getApiResults($client, ['activity' => $this->activityA->getId()]);

        self::assertCount(1, $results);
        self::assertEquals($this->regularUser->getId(), $results[0]['user']);
    }

    public function testTeamleadDoesNotSeeNonTeamMembersWithMultipleFilters(): void
    {
        $today = new \DateTime('today');
        $begin = (clone $today)->modify('-2 hours');
        $end = (clone $today)->modify('-1 hour');

        $this->createTimesheet($this->memberA, $this->projectA, $this->activityA, $begin, $end, true, false);
        $this->createTimesheet($this->memberB, $this->projectA, $this->activityA, $begin, $end, true, false);

        $client = $this->getClientForUser($this->teamleadA);

        $results = $this->getApiResults($client, [
            'project' => $this->projectA->getId(),
            'billable' => 1,
        ]);

        self::assertCount(1, $results);
        self::assertEquals($this->memberA->getId(), $results[0]['user']);
    }

    public function testDateRangeWithTimezoneConsideration(): void
    {
        $factory = DateTimeFactory::createByUser($this->regularUser);
        $today = $factory->createDateTime('today');
        $todayStart = (clone $today)->setTime(0, 0, 0);
        $todayEnd = (clone $today)->setTime(23, 59, 59);

        $yesterdayStart = (clone $todayStart)->modify('-1 day');
        $yesterdayEnd = (clone $todayEnd)->modify('-1 day');

        $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $yesterdayStart, $yesterdayEnd);
        $todayTs = $this->createTimesheet($this->regularUser, $this->projectA, $this->activityA, $todayStart, $todayEnd);

        $client = $this->getClientForUser($this->regularUser);

        $results = $this->getApiResults($client, [
            'begin' => $todayStart->format(self::DATE_FORMAT_HTML5),
            'end' => $todayEnd->format(self::DATE_FORMAT_HTML5),
        ]);

        self::assertCount(1, $results);
        self::assertEquals($todayTs->getId(), $results[0]['id']);
    }
}
