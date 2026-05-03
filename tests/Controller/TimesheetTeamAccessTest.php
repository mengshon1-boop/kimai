<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
class TimesheetTeamAccessTest extends AbstractControllerBaseTestCase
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

    private function createTimesheetForUser(User $user): Timesheet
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
        $timesheet->setEnd(new \DateTime('-1 hour'));
        $timesheet->setDuration(3600);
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

    public function testTeamleadCanViewOwnTeamMemberTimesheetViaTeamTimesheetRoute(): void
    {
        $client = $this->loginUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberA);

        $this->request($client, '/team/timesheet/' . $timesheet->getId() . '/edit');

        self::assertTrue($client->getResponse()->isSuccessful());
    }

    public function testTeamleadCannotViewOtherTeamMemberTimesheetViaTeamTimesheetRoute(): void
    {
        $client = $this->loginUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberB);

        $this->request($client, '/team/timesheet/' . $timesheet->getId() . '/edit');

        $this->assertAccessDenied($client);
    }

    public function testTeamleadCanEditOwnTeamMemberTimesheetViaTeamTimesheetRoute(): void
    {
        $client = $this->loginUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberA);

        $this->request($client, '/team/timesheet/' . $timesheet->getId() . '/edit');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_admin_edit_form]')->form();
        $form['timesheet_admin_edit_form']['description'] = 'Updated by teamlead via team route';

        $client->submit($form);

        $this->assertIsRedirect($client, $this->createUrl('/team/timesheet/'));

        $em = $this->getEntityManager();
        $em->clear();
        $freshTimesheet = $em->getRepository(Timesheet::class)->find($timesheet->getId());
        self::assertEquals('Updated by teamlead via team route', $freshTimesheet->getDescription());
    }

    public function testTeamleadCannotEditOtherTeamMemberTimesheetViaTeamTimesheetRoute(): void
    {
        $client = $this->loginUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberB);
        $snapshot = $this->getTimesheetSnapshot($timesheet);
        $initialCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);

        $this->request($client, '/team/timesheet/' . $timesheet->getId() . '/edit', 'POST', [
            'timesheet_admin_edit_form' => [
                'description' => 'Hacked description',
                'project' => $timesheet->getProject()->getId(),
                'activity' => $timesheet->getActivity()->getId(),
            ]
        ]);

        $this->assertAccessDenied($client);

        $this->assertTimesheetUnchanged($timesheet, $snapshot);

        $finalCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);
        self::assertEquals($initialCount, $finalCount, 'No new timesheets should be created');
    }

    public function testTeamleadCanDuplicateOwnTeamMemberTimesheetViaTeamTimesheetRoute(): void
    {
        $client = $this->loginUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberA);
        $initialCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);

        $this->request($client, '/team/timesheet/' . $timesheet->getId() . '/duplicate');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_admin_edit_form]')->form();
        $client->submit($form);

        $this->assertIsRedirect($client, $this->createUrl('/team/timesheet/'));

        $finalCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);
        self::assertEquals($initialCount + 1, $finalCount, 'Duplicate should create new timesheet');
    }

    public function testTeamleadCannotDuplicateOtherTeamMemberTimesheetViaTeamTimesheetRoute(): void
    {
        $client = $this->loginUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberB);
        $snapshot = $this->getTimesheetSnapshot($timesheet);
        $initialCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);

        $this->request($client, '/team/timesheet/' . $timesheet->getId() . '/duplicate');

        $this->assertAccessDenied($client);

        $this->assertTimesheetUnchanged($timesheet, $snapshot);

        $finalCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);
        self::assertEquals($initialCount, $finalCount, 'No duplicate should be created for unauthorized access');
    }

    public function testRegularUserCanViewOwnTimesheet(): void
    {
        $client = $this->loginUser($this->memberA);
        $timesheet = $this->createTimesheetForUser($this->memberA);

        $this->request($client, '/timesheet/' . $timesheet->getId() . '/edit');

        self::assertTrue($client->getResponse()->isSuccessful());
    }

    public function testRegularUserCannotViewOtherUserTimesheet(): void
    {
        $client = $this->loginUser($this->memberA);
        $timesheet = $this->createTimesheetForUser($this->memberB);

        $this->request($client, '/timesheet/' . $timesheet->getId() . '/edit');

        $this->assertAccessDenied($client);
    }

    public function testRegularUserCannotAccessTeamTimesheetRoute(): void
    {
        $client = $this->loginUser($this->memberA);
        $timesheet = $this->createTimesheetForUser($this->memberB);

        $this->request($client, '/team/timesheet/' . $timesheet->getId() . '/edit');

        $this->assertAccessDenied($client);
    }

    public function testAdminCanViewAnyTimesheet(): void
    {
        $admin = $this->getUserByRole(User::ROLE_ADMIN);
        $client = $this->loginUser($admin);

        $timesheetA = $this->createTimesheetForUser($this->memberA);
        $timesheetB = $this->createTimesheetForUser($this->memberB);

        $this->request($client, '/team/timesheet/' . $timesheetA->getId() . '/edit');
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->request($client, '/team/timesheet/' . $timesheetB->getId() . '/edit');
        self::assertTrue($client->getResponse()->isSuccessful());
    }

    public function testSuperAdminCanViewAnyTimesheet(): void
    {
        $superAdmin = $this->getUserByRole(User::ROLE_SUPER_ADMIN);
        $client = $this->loginUser($superAdmin);

        $timesheetA = $this->createTimesheetForUser($this->memberA);
        $timesheetB = $this->createTimesheetForUser($this->memberB);

        $this->request($client, '/team/timesheet/' . $timesheetA->getId() . '/edit');
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->request($client, '/team/timesheet/' . $timesheetB->getId() . '/edit');
        self::assertTrue($client->getResponse()->isSuccessful());
    }

    public function testTeamleadAccessDeniedDoesNotModifyDatabase(): void
    {
        $client = $this->loginUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($this->memberB);
        $snapshot = $this->getTimesheetSnapshot($timesheet);
        $initialCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);

        $testCases = [
            ['url' => '/team/timesheet/' . $timesheet->getId() . '/edit', 'method' => 'GET'],
            ['url' => '/team/timesheet/' . $timesheet->getId() . '/duplicate', 'method' => 'GET'],
        ];

        foreach ($testCases as $testCase) {
            $this->request($client, $testCase['url'], $testCase['method']);
            $this->assertAccessDenied($client);
        }

        $this->assertTimesheetUnchanged($timesheet, $snapshot);

        $finalCount = $this->getEntityManager()->getRepository(Timesheet::class)->count([]);
        self::assertEquals($initialCount, $finalCount, 'No timesheets should be created or modified');
    }

    public function testUserWithoutTeamCanBeAccessedByTeamlead_ExistingProductDesign(): void
    {
        $em = $this->getEntityManager();
        $userWithoutTeam = $this->createNewUser('no_team_user', User::ROLE_USER);
        $em->flush();

        $client = $this->loginUser($this->teamleadA);
        $timesheet = $this->createTimesheetForUser($userWithoutTeam);

        $this->request($client, '/team/timesheet/' . $timesheet->getId() . '/edit');

        self::assertTrue($client->getResponse()->isSuccessful(), 
            'User without team is accessible by teamlead - this is existing product design. ' .
            'See TimesheetVoterTest::testTeamleadGrantedWhenOwnerHasNoTeams() for reference.'
        );
    }
}
