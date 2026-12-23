<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace bookingextension_oneclick;

use advanced_testcase;
use bookingextension_oneclick\local\instance_overview;
use bookingextension_oneclick\local\provisioner_client;

/**
 * States and actions on the "My sites" page, with the provisioner replaced by a fake.
 *
 * @package    bookingextension_oneclick
 * @category   test
 * @covers     \bookingextension_oneclick\local\instance_overview
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class instance_overview_test extends advanced_testcase {
    /** @var int Fixed "now" of the tests: 2027-01-10 12:00 UTC. */
    private const NOW = 1799582400;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * A client that answers from prepared results and records the calls.
     *
     * @param array $answers Method name => client result.
     * @return provisioner_client Fake with a public list $calls of [method, jobid, userid].
     */
    private function fake_client(array $answers): provisioner_client {
        return new class ($answers) extends provisioner_client {
            /** @var array Calls made. */
            public array $calls = [];

            /** @var array Prepared answers. */
            private array $answers;

            /**
             * Constructor.
             *
             * @param array $answers
             */
            public function __construct(array $answers) {
                parent::__construct('http://provisioner.invalid', 'secret');
                $this->answers = $answers;
            }

            /**
             * Prepared answer of a method.
             *
             * @param string $method
             * @return array
             */
            private function answer(string $method): array {
                return $this->answers[$method] ?? ['ok' => false, 'httpcode' => 0, 'body' => [], 'detail' => ''];
            }

            /**
             * Fake of GET /jobs.
             *
             * @param int $requesteruserid
             * @return array
             */
            public function list_jobs(int $requesteruserid): array {
                $this->calls[] = ['list_jobs', 0, $requesteruserid];
                return $this->answer('list_jobs');
            }

            /**
             * Fake of GET /admin/jobs.
             *
             * @param int $operatoruserid
             * @param int $limit
             * @param int $offset
             * @return array
             */
            public function list_all_jobs(int $operatoruserid, int $limit = 200, int $offset = 0): array {
                $this->calls[] = ['list_all_jobs', 0, $operatoruserid];
                return $this->answer('list_all_jobs');
            }

            /**
             * Fake of POST /jobs/{id}/delete.
             *
             * @param int $jobid
             * @param int $requesteruserid
             * @return array
             */
            public function delete_instance(int $jobid, int $requesteruserid): array {
                $this->calls[] = ['delete_instance', $jobid, $requesteruserid];
                return $this->answer('delete_instance');
            }

            /**
             * Fake of POST /jobs/{id}/restore.
             *
             * @param int $jobid
             * @param int $requesteruserid
             * @return array
             */
            public function restore_instance(int $jobid, int $requesteruserid): array {
                $this->calls[] = ['restore_instance', $jobid, $requesteruserid];
                return $this->answer('restore_instance');
            }
        };
    }

    /**
     * One job as GET /jobs sends it.
     *
     * @param int $jobid
     * @param array $override
     * @return array
     */
    private function job(int $jobid, array $override = []): array {
        return array_merge([
            'job_id' => $jobid,
            'status' => 'ready',
            'review_status' => 'not_required',
            'cleanup_status' => 'not_started',
            'template_id' => 'sport1',
            'target_release' => 'site' . $jobid,
            'target_host' => 'site' . $jobid . '.sofabooking.com',
            'payment_status' => 'unpaid',
            'paid_at' => null,
            'created_at' => '2026-12-23T12:00:00+00:00',
            'expires_at' => '2027-01-22T12:00:00+00:00',
            'site_name' => 'Site ' . $jobid,
            'trial_ends_at' => '2027-01-22T12:00:00+00:00',
            'deletion_state' => null,
            'soft_deleted_at' => null,
            'delete_after' => null,
            'offline_reason' => null,
        ], $override);
    }

    /**
     * Every state of a job and the actions it allows.
     *
     * @dataProvider state_provider
     * @param array $override Fields of the job.
     * @param string $state Expected state.
     * @param array $actions Expected [canopen, candelete, canrestore, inprogress, needspayment].
     */
    public function test_state_and_actions(array $override, string $state, array $actions): void {
        $instance = instance_overview::describe($this->job(7, $override), self::NOW);
        $this->assertSame($state, $instance['state']);
        $this->assertSame($actions, [
            $instance['canopen'],
            $instance['candelete'],
            $instance['canrestore'],
            $instance['inprogress'],
            $instance['needspayment'],
        ]);
        $this->assertNotEmpty($instance['statelabel']);
    }

    /**
     * Data for test_state_and_actions.
     *
     * @return array
     */
    public static function state_provider(): array {
        $offline = ['deletion_state' => 'soft_deleted', 'delete_after' => '2027-02-01T12:00:00+00:00'];
        return [
            'trial' => [[], instance_overview::STATE_TRIAL, [true, true, false, false, false]],
            'paid' => [
                ['payment_status' => 'paid', 'trial_ends_at' => null],
                instance_overview::STATE_PAID,
                [true, true, false, false, false],
            ],
            'waiting for review' => [
                ['status' => 'pending', 'review_status' => 'pending'],
                instance_overview::STATE_REVIEW,
                [false, false, false, true, false],
            ],
            'being created' => [
                ['status' => 'running'],
                instance_overview::STATE_CREATING,
                [false, false, false, true, false],
            ],
            'deleted by the owner' => [
                $offline + ['offline_reason' => 'deleted'],
                instance_overview::STATE_OFFLINE_DELETED,
                [false, false, true, false, false],
            ],
            'trial ended unpaid' => [
                $offline + ['offline_reason' => 'trial_ended'],
                instance_overview::STATE_OFFLINE_UNPAID,
                [false, false, false, false, true],
            ],
            'failed' => [['status' => 'failed'], instance_overview::STATE_FAILED, [false, false, false, false, false]],
            'expired' => [['status' => 'expired'], instance_overview::STATE_DELETED, [false, false, false, false, false]],
            'cancelled' => [['status' => 'cancelled'], instance_overview::STATE_DELETED, [false, false, false, false, false]],
            'purged' => [
                ['deletion_state' => 'purged'],
                instance_overview::STATE_DELETED,
                [false, false, false, false, false],
            ],
        ];
    }

    /**
     * The texts say how long the trial runs and until when the data is kept.
     */
    public function test_detail_texts(): void {
        $trial = instance_overview::describe($this->job(1), self::NOW);
        $this->assertStringContainsString('12', $trial['detail']);
        $this->assertSame('Site 1', $trial['name']);
        $this->assertSame('https://site1.sofabooking.com', $trial['url']);

        $lastday = instance_overview::describe($this->job(1), strtotime('2027-01-22T08:00:00+00:00'));
        $this->assertStringContainsString('1 ', $lastday['detail']);

        $over = instance_overview::describe($this->job(1), strtotime('2027-01-23T12:00:00+00:00'));
        $this->assertSame(get_string('instances_detail_trial_over', 'bookingextension_oneclick'), $over['detail']);

        $offline = instance_overview::describe($this->job(1, [
            'deletion_state' => 'soft_deleted',
            'offline_reason' => 'deleted',
            'delete_after' => '2027-02-01T12:00:00+00:00',
        ]), self::NOW);
        $this->assertStringContainsString('2027', $offline['detail']);

        // A job of an older provisioner without the new fields still gives a usable row.
        $old = instance_overview::describe([
            'job_id' => 3,
            'status' => 'ready',
            'target_host' => 'old.sofabooking.com',
            'payment_status' => 'unpaid',
        ], self::NOW);
        $this->assertSame(instance_overview::STATE_TRIAL, $old['state']);
        $this->assertSame('old.sofabooking.com', $old['name']);
        $this->assertSame('', $old['detail']);
    }

    /**
     * The list is split into existing and ended instances, and asked for the right user.
     */
    public function test_for_user_splits_current_and_ended(): void {
        $jobs = [$this->job(1), $this->job(2, ['status' => 'pending'])];
        for ($i = 10; $i < 25; $i++) {
            $jobs[] = $this->job($i, ['status' => 'cancelled']);
        }
        $client = $this->fake_client(['list_jobs' => ['ok' => true, 'httpcode' => 200, 'body' => $jobs, 'detail' => '']]);
        $overview = (new instance_overview($client))->for_user(42, self::NOW);

        $this->assertTrue($overview['ok']);
        $this->assertSame([1, 2], array_column($overview['current'], 'jobid'));
        $this->assertCount(instance_overview::MAX_ENDED, $overview['ended']);
        $this->assertSame([['list_jobs', 0, 42]], $client->calls);
        $this->assertArrayNotHasKey('owneremail', $overview['current'][0]);
    }

    /**
     * The operator view keeps the owner and all ended instances.
     */
    public function test_for_all_keeps_the_owner(): void {
        $jobs = [$this->job(1, ['requester_email' => 'owner@example.com', 'requester_user_id' => 5, 'error_summary' => null])];
        for ($i = 10; $i < 25; $i++) {
            $jobs[] = $this->job($i, ['status' => 'failed', 'requester_email' => 'x@example.com', 'error_summary' => 'boom']);
        }
        $client = $this->fake_client(['list_all_jobs' => ['ok' => true, 'httpcode' => 200, 'body' => $jobs, 'detail' => '']]);
        $overview = (new instance_overview($client))->for_all(2, self::NOW);

        $this->assertSame('owner@example.com', $overview['current'][0]['owneremail']);
        $this->assertCount(15, $overview['ended']);
        $this->assertSame('boom', $overview['ended'][0]['errorsummary']);
    }

    /**
     * An unreachable provisioner gives an error text and no rows.
     */
    public function test_provisioner_down(): void {
        $client = $this->fake_client([]);
        $overview = (new instance_overview($client))->for_user(42, self::NOW);
        $this->assertFalse($overview['ok']);
        $this->assertSame(get_string('error_transport', 'bookingextension_oneclick'), $overview['error']);
        $this->assertSame([], $overview['current']);
        $this->assertNull((new instance_overview($client))->get_for_user(42, 1));
    }

    /**
     * Delete and restore go to the provisioner as the acting user; refusals are passed on.
     */
    public function test_delete_and_restore(): void {
        $client = $this->fake_client([
            'list_jobs' => ['ok' => true, 'httpcode' => 200, 'body' => [$this->job(1)], 'detail' => ''],
            'delete_instance' => [
                'ok' => true,
                'httpcode' => 202,
                'body' => ['job_id' => 1, 'deletion_state' => 'soft_deleted', 'delete_after' => '2027-02-09T12:00:00+00:00'],
                'detail' => '',
            ],
            'restore_instance' => [
                'ok' => false,
                'httpcode' => 409,
                'body' => [],
                'detail' => 'This instance is offline because the trial ended without a payment.',
            ],
        ]);
        $overview = new instance_overview($client);

        $this->assertSame(1, $overview->get_for_user(42, 1)['jobid']);
        $this->assertNull($overview->get_for_user(42, 99));

        $deleted = $overview->delete(42, 1);
        $this->assertTrue($deleted['ok']);
        $this->assertStringContainsString('2027', $deleted['message']);

        $restored = $overview->restore(42, 1);
        $this->assertFalse($restored['ok']);
        $this->assertStringContainsString('without a payment', $restored['message']);

        $this->assertContains(['delete_instance', 1, 42], $client->calls);
        $this->assertContains(['restore_instance', 1, 42], $client->calls);

        $gone = $this->fake_client(['restore_instance' => ['ok' => false, 'httpcode' => 404, 'body' => [], 'detail' => 'x']]);
        $this->assertSame(
            get_string('error_job_not_found', 'bookingextension_oneclick'),
            (new instance_overview($gone))->restore(42, 5)['message']
        );
    }
}
