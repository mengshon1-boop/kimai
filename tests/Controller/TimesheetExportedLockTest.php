<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller;

use App\Entity\Timesheet;
use App\Entity\User;
use App\Tests\DataFixtures\TimesheetFixtures;
use App\Timesheet\DateTimeFactory;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests to verify that exported timesheets are properly locked.
 * 
 * This test class covers:
 * - Web controller actions (edit, duplicate, multi-update)
 * - API endpoints (PATCH, duplicate, restart)
 * - Permission checks (user vs admin with edit_exported_timesheet)
 * - Data integrity (verifying locked records cannot be modified)
 */
#[Group('integration')]
class TimesheetExportedLockTest extends AbstractControllerBaseTestCase
{
    protected function assertTimesheetNotChanged(Timesheet $original, Timesheet $current): void
    {
        self::assertEquals($original->getBegin()->format('Y-m-d H:i:s'), $current->getBegin()->format('Y-m-d H:i:s'), 'Begin time was changed');
        self::assertEquals($original->getEnd()?->format('Y-m-d H:i:s'), $current->getEnd()?->format('Y-m-d H:i:s'), 'End time was changed');
        self::assertEquals($original->getDuration(), $current->getDuration(), 'Duration was changed');
        self::assertEquals($original->getProject()?->getId(), $current->getProject()?->getId(), 'Project was changed');
        self::assertEquals($original->getActivity()?->getId(), $current->getActivity()?->getId(), 'Activity was changed');
        self::assertEquals($original->getRate(), $current->getRate(), 'Rate was changed');
        self::assertEquals($original->isExported(), $current->isExported(), 'Exported state was changed');
    }

    protected function createExportedTimesheetForUser(User $user): Timesheet
    {
        $dateTime = new DateTimeFactory(new \DateTimeZone('Europe/London'));
        $begin = $dateTime->createDateTime('-8 hours');
        $end = $dateTime->createDateTime();

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(1);
        $fixture->setUser($user);
        $fixture->setFixedStartDate($begin);
        $fixture->setCallback(function (Timesheet $timesheet) use ($begin, $end): void {
            $timesheet->setBegin($begin);
            $timesheet->setEnd($end);
            $timesheet->setExported(true);
            $timesheet->setDescription('Exported test timesheet');
            $timesheet->setHourlyRate(100);
            $timesheet->setRate(800);
        });

        $timesheets = $this->importFixture($fixture);
        
        return $timesheets[0];
    }

    protected function createNonExportedTimesheetForUser(User $user): Timesheet
    {
        $dateTime = new DateTimeFactory(new \DateTimeZone('Europe/London'));
        $begin = $dateTime->createDateTime('-8 hours');
        $end = $dateTime->createDateTime();

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(1);
        $fixture->setUser($user);
        $fixture->setFixedStartDate($begin);
        $fixture->setCallback(function (Timesheet $timesheet) use ($begin, $end): void {
            $timesheet->setBegin($begin);
            $timesheet->setEnd($end);
            $timesheet->setExported(false);
            $timesheet->setDescription('Non-exported test timesheet');
            $timesheet->setHourlyRate(100);
            $timesheet->setRate(800);
        });

        $timesheets = $this->importFixture($fixture);
        
        return $timesheets[0];
    }

    public function testUserCannotEditExportedTimesheetViaWeb(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $timesheet = $this->createExportedTimesheetForUser($user);
        $originalTimesheet = clone $timesheet;
        $id = $timesheet->getId();

        $this->assertAccessIsGranted($client, '/timesheet/' . $id . '/edit');
        
        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        
        $formData = [
            'timesheet_edit_form' => [
                'description' => 'Modified description',
                'begin_date' => '01/01/2025',
                'begin_time' => '09:00 AM',
                'end_time' => '05:00 PM',
                'project' => 1,
                'activity' => 1,
            ]
        ];

        $client->submit($form, $formData);

        $response = $client->getResponse();
        self::assertFalse($response->isRedirection(), 'Form should not redirect on validation error');
        
        $em = $this->getEntityManager();
        $em->clear();
        $currentTimesheet = $em->getRepository(Timesheet::class)->find($id);
        
        $this->assertTimesheetNotChanged($originalTimesheet, $currentTimesheet);
    }

    public function testUserCannotEditExportedTimesheetViaApi(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $timesheet = $this->createExportedTimesheetForUser($user);
        $originalTimesheet = clone $timesheet;
        $id = $timesheet->getId();

        $data = [
            'begin' => '2025-01-01T09:00:00',
            'end' => '2025-01-01T17:00:00',
            'description' => 'Modified via API',
            'project' => 1,
            'activity' => 1,
        ];
        $json = json_encode($data);
        self::assertIsString($json);

        $this->request($client, '/api/timesheets/' . $id, 'PATCH', [], $json);
        
        $response = $client->getResponse();
        self::assertFalse($response->isSuccessful(), 'API should return error for exported timesheet');
        
        $em = $this->getEntityManager();
        $em->clear();
        $currentTimesheet = $em->getRepository(Timesheet::class)->find($id);
        
        $this->assertTimesheetNotChanged($originalTimesheet, $currentTimesheet);
    }

    public function testUserCannotDuplicateExportedTimesheetViaWeb(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $timesheet = $this->createExportedTimesheetForUser($user);
        $id = $timesheet->getId();

        $this->request($client, '/timesheet/' . $id . '/duplicate');
        
        $response = $client->getResponse();
        self::assertFalse($response->isSuccessful(), 'Duplicate page should not be accessible for exported timesheet');
        $this->assertAccessDenied($client);

        $em = $this->getEntityManager();
        $count = $em->getRepository(Timesheet::class)->count([]);
        self::assertEquals(1, $count, 'No new timesheet should be created');
    }

    public function testUserCannotDuplicateExportedTimesheetViaApi(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $timesheet = $this->createExportedTimesheetForUser($user);
        $id = $timesheet->getId();

        $this->request($client, '/api/timesheets/' . $id . '/duplicate', 'PATCH');
        
        $response = $client->getResponse();
        self::assertEquals(403, $response->getStatusCode(), 'API should return 403 for duplicate on exported timesheet');
        
        $em = $this->getEntityManager();
        $count = $em->getRepository(Timesheet::class)->count([]);
        self::assertEquals(1, $count, 'No new timesheet should be created');
    }

    public function testUserCannotRestartExportedTimesheetViaApi(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $timesheet = $this->createExportedTimesheetForUser($user);
        $originalTimesheet = clone $timesheet;
        $id = $timesheet->getId();

        $this->request($client, '/api/timesheets/' . $id . '/restart', 'PATCH');
        
        $response = $client->getResponse();
        self::assertFalse($response->isSuccessful(), 'API should return error for restart on exported timesheet');
        
        $em = $this->getEntityManager();
        $count = $em->getRepository(Timesheet::class)->count([]);
        self::assertEquals(1, $count, 'No new timesheet should be created');
        
        $em->clear();
        $currentTimesheet = $em->getRepository(Timesheet::class)->find($id);
        $this->assertTimesheetNotChanged($originalTimesheet, $currentTimesheet);
    }

    public function testUserCannotBatchUpdateExportedTimesheet(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $fixture = new TimesheetFixtures();
        $fixture->setAmount(3);
        $fixture->setUser($user);
        $fixture->setCallback(function (Timesheet $timesheet): void {
            $timesheet->setExported(true);
        });
        $timesheets = $this->importFixture($fixture);
        
        $originalTimesheets = [];
        foreach ($timesheets as $ts) {
            $originalTimesheets[$ts->getId()] = clone $ts;
        }
        
        $ids = implode(',', array_keys($originalTimesheets));

        $this->assertAccessIsGranted($client, '/timesheet/');
        
        $form = $client->getCrawler()->filter('form[name=multi_update_table]')->form();
        $node = $form->getFormNode();
        $node->setAttribute('action', $this->createUrl('/timesheet/multi-update'));

        $client->submit($form, [
            'multi_update_table' => [
                'entities' => $ids
            ]
        ]);

        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_multi_update]')->form();
        
        $client->submit($form, [
            'timesheet_multi_update' => [
                'exported' => false,
                'tags' => 'modified-tag',
            ]
        ]);

        $em = $this->getEntityManager();
        $em->clear();
        
        foreach ($originalTimesheets as $id => $original) {
            $current = $em->getRepository(Timesheet::class)->find($id);
            $this->assertTimesheetNotChanged($original, $current);
        }
    }

    public function testAdminCanEditExportedTimesheetViaWeb(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $timesheet = $this->createExportedTimesheetForUser($user);
        $id = $timesheet->getId();

        $this->assertAccessIsGranted($client, '/timesheet/' . $id . '/edit');
        
        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        
        $formData = [
            'timesheet_edit_form' => [
                'description' => 'Modified by admin',
                'project' => 1,
                'activity' => 1,
            ]
        ];

        $client->submit($form, $formData);

        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));
        $client->followRedirect();
        
        $em = $this->getEntityManager();
        $em->clear();
        $currentTimesheet = $em->getRepository(Timesheet::class)->find($id);
        
        self::assertEquals('Modified by admin', $currentTimesheet->getDescription());
    }

    public function testAdminCanEditExportedTimesheetViaApi(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $timesheet = $this->createExportedTimesheetForUser($user);
        $id = $timesheet->getId();

        $data = [
            'description' => 'Modified by admin via API',
        ];
        $json = json_encode($data);
        self::assertIsString($json);

        $this->request($client, '/api/timesheets/' . $id, 'PATCH', [], $json);
        
        $response = $client->getResponse();
        self::assertTrue($response->isSuccessful(), 'API should succeed for admin with edit_exported_timesheet permission');
        
        $em = $this->getEntityManager();
        $em->clear();
        $currentTimesheet = $em->getRepository(Timesheet::class)->find($id);
        
        self::assertEquals('Modified by admin via API', $currentTimesheet->getDescription());
    }

    public function testSuperAdminCanEditExportedTimesheetViaApi(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $timesheet = $this->createExportedTimesheetForUser($user);
        $id = $timesheet->getId();

        $data = [
            'description' => 'Modified by super admin via API',
        ];
        $json = json_encode($data);
        self::assertIsString($json);

        $this->request($client, '/api/timesheets/' . $id, 'PATCH', [], $json);
        
        $response = $client->getResponse();
        self::assertTrue($response->isSuccessful(), 'API should succeed for super admin');
        
        $em = $this->getEntityManager();
        $em->clear();
        $currentTimesheet = $em->getRepository(Timesheet::class)->find($id);
        
        self::assertEquals('Modified by super admin via API', $currentTimesheet->getDescription());
    }

    public function testExportedTimesheetNotIncludedInNonExportedFilter(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $this->createExportedTimesheetForUser($user);
        $this->createNonExportedTimesheetForUser($user);

        $this->request($client, '/api/timesheets?exported=0', 'GET');
        
        $response = $client->getResponse();
        self::assertTrue($response->isSuccessful());
        
        $content = $response->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);
        
        self::assertIsArray($result);
        self::assertEquals(1, count($result), 'Should only return non-exported timesheets');
        
        foreach ($result as $timesheet) {
            self::assertFalse($timesheet['exported'], 'All returned timesheets should be non-exported');
        }
    }

    public function testExportedTimesheetIncludedInExportedFilter(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $this->createExportedTimesheetForUser($user);
        $this->createNonExportedTimesheetForUser($user);

        $this->request($client, '/api/timesheets?exported=1', 'GET');
        
        $response = $client->getResponse();
        self::assertTrue($response->isSuccessful());
        
        $content = $response->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);
        
        self::assertIsArray($result);
        self::assertEquals(1, count($result), 'Should only return exported timesheets');
        
        foreach ($result as $timesheet) {
            self::assertTrue($timesheet['exported'], 'All returned timesheets should be exported');
        }
    }

    public function testUserCannotDeleteExportedTimesheetViaApi(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $timesheet = $this->createExportedTimesheetForUser($user);
        $originalTimesheet = clone $timesheet;
        $id = $timesheet->getId();

        $this->request($client, '/api/timesheets/' . $id, 'DELETE');
        
        $response = $client->getResponse();
        self::assertEquals(403, $response->getStatusCode(), 'API should return 403 for delete on exported timesheet');
        
        $em = $this->getEntityManager();
        $em->clear();
        $currentTimesheet = $em->getRepository(Timesheet::class)->find($id);
        
        self::assertNotNull($currentTimesheet, 'Exported timesheet should not be deleted');
        $this->assertTimesheetNotChanged($originalTimesheet, $currentTimesheet);
    }

    public function testAdminCanDeleteExportedTimesheetViaApi(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $timesheet = $this->createExportedTimesheetForUser($user);
        $id = $timesheet->getId();

        $this->request($client, '/api/timesheets/' . $id, 'DELETE');
        
        $response = $client->getResponse();
        self::assertEquals(204, $response->getStatusCode(), 'API should return 204 for admin delete on exported timesheet');
        
        $em = $this->getEntityManager();
        $em->clear();
        $currentTimesheet = $em->getRepository(Timesheet::class)->find($id);
        
        self::assertNull($currentTimesheet, 'Admin should be able to delete exported timesheet');
    }

    public function testUserCannotSetExportedViaApi(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $timesheet = $this->createNonExportedTimesheetForUser($user);
        $id = $timesheet->getId();

        $data = [
            'exported' => true,
        ];
        $json = json_encode($data);
        self::assertIsString($json);

        $this->request($client, '/api/timesheets/' . $id, 'PATCH', [], $json);
        
        $em = $this->getEntityManager();
        $em->clear();
        $currentTimesheet = $em->getRepository(Timesheet::class)->find($id);
        
        self::assertFalse($currentTimesheet->isExported(), 'Regular user should not be able to set exported flag');
    }

    public function testTeamleadCannotEditExportedTimesheetViaApi(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $user = $this->getUserByRole(User::ROLE_USER);
        
        $timesheet = $this->createExportedTimesheetForUser($user);
        $originalTimesheet = clone $timesheet;
        $id = $timesheet->getId();

        $data = [
            'description' => 'Modified by teamlead',
        ];
        $json = json_encode($data);
        self::assertIsString($json);

        $this->request($client, '/api/timesheets/' . $id, 'PATCH', [], $json);
        
        $response = $client->getResponse();
        self::assertFalse($response->isSuccessful(), 'API should return error for teamlead without edit_exported_timesheet permission');
        
        $em = $this->getEntityManager();
        $em->clear();
        $currentTimesheet = $em->getRepository(Timesheet::class)->find($id);
        
        $this->assertTimesheetNotChanged($originalTimesheet, $currentTimesheet);
    }
}
