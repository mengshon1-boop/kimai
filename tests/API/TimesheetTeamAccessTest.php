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
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
class TimesheetTeamAccessTest extends APIControllerBaseTestCase
{
    private ?User $teamleadA = null;
    private ?User $teamleadB = null;
    private ?User $memberA = null;
    private ?User $memberB = null;
    private ?Team $teamA = null;
    private ?Team $teamB = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupTeamStructure();
    }

    private function setupTeamStructure(): void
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

    private function createTimesheetForUser(User $user, bool $running = false): Timesheet
    {
        $em = $this->getEntityManager();

        $customer = new Customer('Test Customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $project = new Project();
        $project->setName('Test Project');
        $project->setCustomer($customer);
        $em->persist($project);

        $activity = new Activity();
        $activity->setName('Test Activity');
        $activity->setProject($project);
        $em->persist($activity);

        $timesheet = new Timesheet();
        $timesheet->setUser($user);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);
        $timesheet->setBegin(new \DateTime('-2 hours'));
        if (!$running) {
            $timesheet->setEnd(new \DateTime('-1 hour'));
            $timesheet->setDuration(3600);
        }
        $timesheet->setDescription('Test timesheet for ' . $user->getUsername());

        $em->persist($timesheet);
        $em->flush();

        return $timesheet;
    }

    private function getTimesheetSnapshot(Timesheet $timesheet): array
    {
        return [
            'begin' => $timesheet->getBegin()?->format('Y-m-d H:i:s'),
            'end' => $timesheet->getEnd()?->format('Y-m-d H:i:s'),
            'duration' => $timesheet->getDuration(),
            'project' => $timesheet->getProject()?->getId(),
            'activity' => $timesheet->getActivity()?->getId(),
            'description' => $timesheet->getDescription(),
        ];
    }

    private function assertTimesheetUnchanged(Timesheet $timesheet, array $snapshot): void
    {
        $em = $this->getEntityManager();
        $em->clear();
        $freshTimesheet = $em->getRepository(Timesheet::class)->find($timesheet->getId());

        self::assertEquals($snapshot['begin'], $freshTimesheet->getBegin()?->format('Y-m-d H:i:s'));
        self::assertEquals($snapshot['end'], $freshTimesheet->getEnd()?->format('Y-m-d H:i:s'));
        self::assertEquals($snapshot['duration'], $freshTimesheet->getDuration());
        self::assertEquals($snapshot['project'], $freshTimesheet->getProject()?->getId());
        self::assertEquals($snapshot['activity'], $freshTimesheet->getActivity()?->getId());
        self::assertEquals($snapshot['description'], $freshTimesheet->getDescription());
    }

    private function getClientForUser(User $user)
    {
        return $this->loginUser($user);
    }

    private function loginUser(User $user)
    {
        $client = static::createClient([], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $user->getApiToken(),
        ]);

        return $client;
    }

    public function testTeamleadCanViewOwnTeamMemberTimesheet(): void
    {
        $client = $this->getClientForUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberA);

        $this->request($client, '/api/timesheets/' . $timesheet->getId());

        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TimesheetEntity', $result);
    }

    public function testTeamleadCannotViewOtherTeamMemberTimesheet(): void
    {
        $client = $this->getClientForUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberB);

        $this->request($client, '/api/timesheets/' . $timesheet->getId());

        $this->assertApiResponseAccessDenied($client->getResponse());
    }

    public function testTeamleadCanEditOwnTeamMemberTimesheet(): void
    {
        $client = $this->getClientForUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberA);

        $data = ['description' => 'Updated via API'];
        $this->request($client, '/api/timesheets/' . $timesheet->getId(), 'PATCH', [], json_encode($data));

        self::assertTrue($client->getResponse()->isSuccessful());

        $em = $this->getEntityManager();
        $em->clear();
        $freshTimesheet = $em->getRepository(Timesheet::class)->find($timesheet->getId());
        self::assertEquals('Updated via API', $freshTimesheet->getDescription());
    }

    public function testTeamleadCannotEditOtherTeamMemberTimesheet(): void
    {
        $client = $this->getClientForUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberB);
        $snapshot = $this->getTimesheetSnapshot($timesheet);
        $initialCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);

        $data = ['description' => 'Hacked via API'];
        $this->request($client, '/api/timesheets/' . $timesheet->getId(), 'PATCH', [], json_encode($data));

        $this->assertApiResponseAccessDenied($client->getResponse());

        $this->assertTimesheetUnchanged($timesheet, $snapshot);

        $finalCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);
        self::assertEquals($initialCount, $finalCount, 'No timesheets should be created');
    }

    public function testTeamleadCanStopOwnTeamMemberRunningTimesheet(): void
    {
        $client = $this->getClientForUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberA, true);

        self::assertNull($timesheet->getEnd());

        $this->request($client, '/api/timesheets/' . $timesheet->getId() . '/stop', 'PATCH');

        self::assertTrue($client->getResponse()->isSuccessful());

        $em = $this->getEntityManager();
        $em->clear();
        $freshTimesheet = $em->getRepository(Timesheet::class)->find($timesheet->getId());
        self::assertNotNull($freshTimesheet->getEnd());
    }

    public function testTeamleadCannotStopOtherTeamMemberRunningTimesheet(): void
    {
        $client = $this->getClientForUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberB, true);
        $snapshot = $this->getTimesheetSnapshot($timesheet);

        self::assertNull($timesheet->getEnd());

        $this->request($client, '/api/timesheets/' . $timesheet->getId() . '/stop', 'PATCH');

        $this->assertApiResponseAccessDenied($client->getResponse());

        $this->assertTimesheetUnchanged($timesheet, $snapshot);

        $em = $this->getEntityManager();
        $em->clear();
        $freshTimesheet = $em->getRepository(Timesheet::class)->find($timesheet->getId());
        self::assertNull($freshTimesheet->getEnd(), 'Timesheet should still be running');
    }

    public function testTeamleadCanRestartOwnTeamMemberTimesheet(): void
    {
        $client = $this->getClientForUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberA);
        $initialCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);

        $this->request($client, '/api/timesheets/' . $timesheet->getId() . '/restart', 'PATCH');

        self::assertTrue($client->getResponse()->isSuccessful());

        $finalCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);
        self::assertEquals($initialCount + 1, $finalCount, 'Restart should create new timesheet');
    }

    public function testTeamleadCannotRestartOtherTeamMemberTimesheet(): void
    {
        $client = $this->getClientForUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberB);
        $snapshot = $this->getTimesheetSnapshot($timesheet);
        $initialCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);

        $this->request($client, '/api/timesheets/' . $timesheet->getId() . '/restart', 'PATCH');

        $this->assertApiResponseAccessDenied($client->getResponse());

        $this->assertTimesheetUnchanged($timesheet, $snapshot);

        $finalCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);
        self::assertEquals($initialCount, $finalCount, 'No new timesheet should be created');
    }

    public function testTeamleadCanDuplicateOwnTeamMemberTimesheet(): void
    {
        $client = $this->getClientForUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberA);
        $initialCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);

        $this->request($client, '/api/timesheets/' . $timesheet->getId() . '/duplicate', 'PATCH');

        self::assertTrue($client->getResponse()->isSuccessful());

        $finalCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);
        self::assertEquals($initialCount + 1, $finalCount, 'Duplicate should create new timesheet');
    }

    public function testTeamleadCannotDuplicateOtherTeamMemberTimesheet(): void
    {
        $client = $this->getClientForUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberB);
        $snapshot = $this->getTimesheetSnapshot($timesheet);
        $initialCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);

        $this->request($client, '/api/timesheets/' . $timesheet->getId() . '/duplicate', 'PATCH');

        $this->assertApiResponseAccessDenied($client->getResponse());

        $this->assertTimesheetUnchanged($timesheet, $snapshot);

        $finalCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);
        self::assertEquals($initialCount, $finalCount, 'No duplicate should be created');
    }

    public function testRegularUserCanViewOwnTimesheet(): void
    {
        $client = $this->getClientForUser($this->memberA);
        $timesheet = $this->createTimesheetForUser($this->memberA);

        $this->request($client, '/api/timesheets/' . $timesheet->getId());

        self::assertTrue($client->getResponse()->isSuccessful());
    }

    public function testRegularUserCannotViewOtherUserTimesheet(): void
    {
        $client = $this->getClientForUser($this->memberA);
        $timesheet = $this->createTimesheetForUser($this->memberB);

        $this->request($client, '/api/timesheets/' . $timesheet->getId());

        $this->assertApiResponseAccessDenied($client->getResponse());
    }

    public function testRegularUserCannotViewTeamleadTimesheet(): void
    {
        $client = $this->getClientForUser($this->memberA);
        $timesheet = $this->createTimesheetForUser($this->teamleadA);

        $this->request($client, '/api/timesheets/' . $timesheet->getId());

        $this->assertApiResponseAccessDenied($client->getResponse());
    }

    public function testAdminCanViewAnyTimesheet(): void
    {
        $admin = $this->getUserByRole(User::ROLE_ADMIN);
        $client = $this->getClientForUser($admin);

        $timesheetA = $this->createTimesheetForUser($this->memberA);
        $timesheetB = $this->createTimesheetForUser($this->memberB);

        $this->request($client, '/api/timesheets/' . $timesheetA->getId());
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->request($client, '/api/timesheets/' . $timesheetB->getId());
        self::assertTrue($client->getResponse()->isSuccessful());
    }

    public function testSuperAdminCanViewAnyTimesheet(): void
    {
        $superAdmin = $this->getUserByRole(User::ROLE_SUPER_ADMIN);
        $client = $this->getClientForUser($superAdmin);

        $timesheetA = $this->createTimesheetForUser($this->memberA);
        $timesheetB = $this->createTimesheetForUser($this->memberB);

        $this->request($client, '/api/timesheets/' . $timesheetA->getId());
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->request($client, '/api/timesheets/' . $timesheetB->getId());
        self::assertTrue($client->getResponse()->isSuccessful());
    }

    public function testFailedApiRequestsDoNotModifyDatabase(): void
    {
        $client = $this->getClientForUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberB);
        $snapshot = $this->getTimesheetSnapshot($timesheet);
        $initialCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);

        $testCases = [
            ['url' => '/api/timesheets/' . $timesheet->getId(), 'method' => 'GET'],
            ['url' => '/api/timesheets/' . $timesheet->getId(), 'method' => 'PATCH', 'data' => ['description' => 'hacked']],
            ['url' => '/api/timesheets/' . $timesheet->getId() . '/stop', 'method' => 'PATCH'],
            ['url' => '/api/timesheets/' . $timesheet->getId() . '/restart', 'method' => 'PATCH'],
            ['url' => '/api/timesheets/' . $timesheet->getId() . '/duplicate', 'method' => 'PATCH'],
        ];

        foreach ($testCases as $testCase) {
            $data = $testCase['data'] ?? [];
            $this->request($client, $testCase['url'], $testCase['method'], [], json_encode($data));
            $this->assertApiResponseAccessDenied($client->getResponse());
        }

        $this->assertTimesheetUnchanged($timesheet, $snapshot);

        $finalCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);
        self::assertEquals($initialCount, $finalCount, 'No timesheets should be created or modified');
    }

    public function testTeamleadCanAccessUserWithoutTeam(): void
    {
        $em = $this->getEntityManager();
        $userWithoutTeam = $this->createNewUser('no_team_user', User::ROLE_USER);
        $em->flush();

        $client = $this->getClientForUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($userWithoutTeam);

        $this->request($client, '/api/timesheets/' . $timesheet->getId());

        self::assertTrue($client->getResponse()->isSuccessful(), 'User without team should be accessible by teamlead');
    }
}
