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

/**
 * Tests of the shared creation path and the creation form.
 *
 * @package    bookingextension_oneclick
 * @category   test
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_oneclick;

use advanced_testcase;
use bookingextension_oneclick\form\create_instance_dynamic_form;
use bookingextension_oneclick\form\create_instance_form;
use bookingextension_oneclick\local\instance_creator;
use bookingextension_oneclick\local\job_repository;
use bookingextension_oneclick\local\provisioner_client;
use bookingextension_oneclick\local\settings_helper;
use bookingextension_oneclick\local\terms_repository;

/**
 * The provisioner is replaced by a client that answers from a script and records the calls.
 *
 * @package    bookingextension_oneclick
 * @category   test
 * @covers     \bookingextension_oneclick\local\instance_creator
 * @covers     \bookingextension_oneclick\local\terms_repository
 * @covers     \bookingextension_oneclick\form\create_instance_form
 * @covers     \bookingextension_oneclick\form\create_instance_dynamic_form
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class instance_creator_test extends advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'bookingextension_oneclick');
        set_config('sharedsecret', 'topsecret', 'bookingextension_oneclick');
        set_config('hostsuffix', 'sofabooking.com', 'bookingextension_oneclick');
        set_config('templates', "blank, An empty site\nsport1, A sports club", 'bookingextension_oneclick');
    }

    /**
     * A client that answers from prepared responses.
     *
     * @param array $answers Method name => response body, or [httpcode, body] for a refusal.
     * @return provisioner_client Fake with a public list $calls of [method, argument].
     */
    private function fake_client(array $answers): provisioner_client {
        return new class ($answers) extends provisioner_client {
            /** @var array Calls made, as [method, argument]. */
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
             * Build the answer for a call.
             *
             * @param string $method
             * @param mixed $argument
             * @return array
             */
            private function answer(string $method, $argument): array {
                $this->calls[] = [$method, $argument];
                $answer = $this->answers[$method] ?? [0, []];
                $refused = array_is_list($answer) && count($answer) === 2 && is_int($answer[0]);
                $code = $refused ? $answer[0] : 200;
                $body = $refused ? $answer[1] : $answer;
                return [
                    'ok' => $code >= 200 && $code < 300,
                    'httpcode' => $code,
                    'body' => $body,
                    'detail' => (string)($body['detail'] ?? ''),
                ];
            }

            /**
             * Fake of the name check.
             *
             * @param string $sitename
             * @return array
             */
            public function check_site_name(string $sitename): array {
                return $this->answer('check_site_name', $sitename);
            }

            /**
             * Fake of the request.
             *
             * @param array $payload
             * @return array
             */
            public function spawn(array $payload): array {
                return $this->answer('spawn', $payload);
            }

            /**
             * Fake of the start.
             *
             * @param int $jobid
             * @return array
             */
            public function execute(int $jobid): array {
                return $this->answer('execute', $jobid);
            }
        };
    }

    /**
     * An accepted request as the provisioner answers it.
     *
     * @param string $reviewstatus
     * @return array
     */
    private function accepted(string $reviewstatus = 'not_required'): array {
        return [
            'job_id' => 42,
            'status' => 'pending',
            'review_status' => $reviewstatus,
            'target_release' => 'yoga-am-see',
            'target_namespace' => 'yoga-am-see',
            'target_host' => 'yoga-am-see.sofabooking.com',
        ];
    }

    /**
     * The name check passes the answer of the provisioner on, with a message for the user.
     */
    public function test_check_name(): void {
        $free = new instance_creator($this->fake_client(['check_site_name' => [
            'available' => true, 'reason' => 'available', 'target_host' => 'yoga-am-see.sofabooking.com',
        ]]));
        $result = $free->check_name(' Yoga am See ');
        $this->assertTrue($result['available']);
        $this->assertSame('yoga-am-see.sofabooking.com', $result['host']);
        $this->assertStringContainsString('yoga-am-see.sofabooking.com', $result['message']);

        foreach (['taken', 'reserved', 'invalid'] as $reason) {
            $creator = new instance_creator($this->fake_client(['check_site_name' => [
                'available' => false, 'reason' => $reason,
            ]]));
            $result = $creator->check_name('studio');
            $this->assertFalse($result['available']);
            $this->assertSame($reason, $result['reason']);
            $this->assertSame(get_string('name_' . $reason, 'bookingextension_oneclick', ''), $result['message']);
        }
    }

    /**
     * A name is never reported as free when the provisioner could not be asked or answers nonsense.
     */
    public function test_check_name_fails_closed(): void {
        $client = $this->fake_client([]);
        $result = (new instance_creator($client))->check_name('   ');
        $this->assertSame('invalid', $result['reason']);
        $this->assertSame([], $client->calls);

        $down = new instance_creator($this->fake_client(['check_site_name' => [503, ['detail' => 'down']]]));
        $this->assertSame('unknown', $down->check_name('studio')['reason']);
        $this->assertFalse($down->check_name('studio')['available']);

        $odd = new instance_creator($this->fake_client(['check_site_name' => ['available' => true, 'reason' => 'taken']]));
        $this->assertFalse($odd->check_name('studio')['available']);
    }

    /**
     * An accepted request: the name goes to the provisioner as typed, the job and the
     * acceptance of the terms are stored, the provisioning is started.
     */
    public function test_create_stores_job_and_acceptance(): void {
        $user = $this->getDataGenerator()->create_user(['email' => 'Owner@Example.com']);
        $client = $this->fake_client(['spawn' => $this->accepted(), 'execute' => ['status' => 'running']]);

        $result = (new instance_creator($client))->create((int)$user->id, ' Yoga am See ', 'blank', '2027-01');

        $this->assertTrue($result['ok']);
        $this->assertSame(42, $result['jobid']);
        $this->assertSame('yoga-am-see.sofabooking.com', $result['host']);
        $this->assertFalse($result['review']);
        $this->assertTrue($result['executestarted']);

        [$method, $payload] = $client->calls[0];
        $this->assertSame('spawn', $method);
        $this->assertSame('Yoga am See', $payload['site_name']);
        $this->assertSame('blank', $payload['template_id']);
        $this->assertSame('owner@example.com', $payload['requester_email']);
        $this->assertSame((int)$user->id, $payload['requester_user_id']);
        $this->assertArrayNotHasKey('target_host', $payload);
        $this->assertSame(30, $payload['trial_days']);
        $this->assertSame(['execute', 42], $client->calls[1]);

        $job = job_repository::get_owned(42, (int)$user->id);
        $this->assertSame('Yoga am See', $job->sitename);
        $this->assertSame('yoga-am-see', $job->targetrelease);
        $this->assertSame('yoga-am-see.sofabooking.com', $job->targethost);
        $this->assertSame('running', $job->status);

        $acceptance = terms_repository::get_latest_for_job(42);
        $this->assertSame((int)$user->id, (int)$acceptance->userid);
        $this->assertSame('2027-01', $acceptance->termsversion);
        $this->assertEqualsWithDelta(time(), (int)$acceptance->timeaccepted, 5);
    }

    /**
     * The trial length of the settings goes to the provisioner; a value out of range falls back to 30.
     *
     * @dataProvider trial_days_provider
     * @param mixed $setting Value of the setting.
     * @param int $expected Days sent.
     */
    public function test_trial_days_setting($setting, int $expected): void {
        set_config('trialdays', $setting, 'bookingextension_oneclick');
        $this->assertSame($expected, settings_helper::get_trial_days());

        $user = $this->getDataGenerator()->create_user();
        $client = $this->fake_client(['spawn' => $this->accepted(), 'execute' => ['status' => 'running']]);
        (new instance_creator($client))->create((int)$user->id, 'Yoga am See', 'blank');
        $this->assertSame($expected, $client->calls[0][1]['trial_days']);
    }

    /**
     * Data for test_trial_days_setting.
     *
     * @return array
     */
    public static function trial_days_provider(): array {
        return [
            'longer trial at the launch' => [60, 60],
            'short trial' => ['14', 14],
            'upper limit' => [365, 365],
            'empty' => ['', 30],
            'zero' => [0, 30],
            'too long' => [400, 30],
        ];
    }

    /**
     * A request that waits for an operator is stored but not started; without terms no acceptance is stored.
     */
    public function test_create_under_review(): void {
        $user = $this->getDataGenerator()->create_user();
        $client = $this->fake_client(['spawn' => $this->accepted('pending')]);

        $result = (new instance_creator($client))->create((int)$user->id, 'Yoga am See', 'blank');

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['review']);
        $this->assertFalse($result['executestarted']);
        $this->assertCount(1, $client->calls);
        $this->assertSame('pending', job_repository::get_owned(42, (int)$user->id)->status);
        $this->assertNull(terms_repository::get_latest_for_job(42));
    }

    /**
     * A refused request leaves nothing behind, and the user gets a message for the case.
     */
    public function test_create_refused(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $cases = [
            [409, 'You already have 1 active trial(s); the limit is 1 per user', 'error_already_active'],
            [409, 'Your email already has 1 active trial(s)', 'error_already_active'],
            [409, 'Requested target already has an active provisioning job.', 'name_taken'],
            [409, 'That site name is reserved. Please choose a different name.', 'name_reserved'],
            [422, 'Requester email must be verified.', 'error_not_verified'],
            [422, 'Provisioning request denied by review override.', 'error_refused'],
            [429, 'The platform is at its global capacity', 'error_rate_limited'],
            [503, 'Database unavailable', 'error_unavailable'],
        ];
        foreach ($cases as [$code, $detail, $string]) {
            $client = $this->fake_client(['spawn' => [$code, ['detail' => $detail]]]);
            $result = (new instance_creator($client))->create((int)$user->id, 'Studio', 'blank', '2027-01');
            $this->assertFalse($result['ok']);
            $this->assertSame($code, $result['httpcode']);
            $this->assertSame(
                get_string($string, 'bookingextension_oneclick', ''),
                instance_creator::error_message($result),
                $detail
            );
            // The wording of the server, with the names of its settings, is not shown.
            $this->assertStringNotContainsString('PROVISIONER_', instance_creator::error_message($result));
        }

        $this->assertSame(0, $DB->count_records(job_repository::TABLE));
        $this->assertSame(0, $DB->count_records(terms_repository::TABLE));
    }

    /**
     * A name is free again once its instance is gone, so two stored jobs can share a release.
     */
    public function test_name_can_be_used_again(): void {
        $first = $this->getDataGenerator()->create_user();
        $second = $this->getDataGenerator()->create_user();

        (new instance_creator($this->fake_client(['spawn' => $this->accepted('pending')])))
            ->create((int)$first->id, 'Yoga am See', 'blank');
        $again = ['job_id' => 43] + $this->accepted('pending');
        $result = (new instance_creator($this->fake_client(['spawn' => $again])))
            ->create((int)$second->id, 'Yoga am See', 'blank');

        $this->assertTrue($result['ok']);
        $this->assertSame('yoga-am-see', job_repository::get_owned(43, (int)$second->id)->targetrelease);
    }

    /**
     * Build the form with a creator whose name check gives the prepared answer.
     *
     * @param array $namecheck Body of the name check.
     * @return create_instance_form
     */
    private function form(array $namecheck): create_instance_form {
        return new create_instance_form(null, [
            'templates' => ['blank' => 'An empty site', 'sport1' => 'A sports club'],
            'creator' => new instance_creator($this->fake_client(['check_site_name' => $namecheck])),
        ]);
    }

    /**
     * Without the checkbox for the terms the form does not pass.
     */
    public function test_form_requires_terms(): void {
        $this->setAdminUser();
        set_config('termsversion', '2027-01', 'bookingextension_oneclick');
        $free = ['available' => true, 'reason' => 'available', 'target_host' => 'studio.sofabooking.com'];
        $data = ['sitename' => 'Studio', 'templateid' => 'blank'];

        $errors = $this->form($free)->validation($data, []);
        $this->assertSame(
            ['acceptterms' => get_string('create_terms_required', 'bookingextension_oneclick')],
            $errors
        );
        $this->assertSame([], $this->form($free)->validation($data + ['acceptterms' => 1], []));

        // No version in force: nothing to accept.
        set_config('termsversion', '', 'bookingextension_oneclick');
        $this->assertSame([], $this->form($free)->validation($data, []));
    }

    /**
     * A taken or reserved name, a missing name and an unknown sample are refused by the form.
     */
    public function test_form_refuses_name_and_sample(): void {
        $this->setAdminUser();
        $free = ['available' => true, 'reason' => 'available', 'target_host' => 'studio.sofabooking.com'];

        foreach (['taken', 'reserved'] as $reason) {
            $errors = $this->form(['available' => false, 'reason' => $reason])
                ->validation(['sitename' => 'Studio', 'templateid' => 'blank'], []);
            $this->assertSame(['sitename' => get_string('name_' . $reason, 'bookingextension_oneclick', '')], $errors);
        }

        $errors = $this->form($free)->validation(['sitename' => '  ', 'templateid' => 'blank'], []);
        $this->assertSame(['sitename' => get_string('err_sitename_required', 'bookingextension_oneclick')], $errors);

        $errors = $this->form($free)->validation(['sitename' => 'Studio', 'templateid' => 'nosuch'], []);
        $this->assertSame(['templategroup' => get_string('err_template_invalid', 'bookingextension_oneclick')], $errors);
    }

    /**
     * Submit the form of the side panel with a creator that answers from prepared responses.
     *
     * @param array $data Submitted fields.
     * @param array $answers Answers of the fake provisioner.
     * @return create_instance_dynamic_form
     */
    private function panel_form(array $data, array $answers): create_instance_dynamic_form {
        create_instance_dynamic_form::$testcreator = new instance_creator($this->fake_client($answers));
        return new create_instance_dynamic_form(
            null,
            null,
            'post',
            '',
            [],
            true,
            create_instance_dynamic_form::mock_ajax_submit($data),
            true
        );
    }

    /**
     * The form of the side panel checks the same fields as the form page and requests the site.
     */
    public function test_panel_form_requires_terms_and_creates(): void {
        global $DB;

        $this->setAdminUser();
        set_config('termsversion', '2027-01', 'bookingextension_oneclick');
        $free = ['available' => true, 'reason' => 'available', 'target_host' => 'yoga-am-see.sofabooking.com'];
        $answers = ['check_site_name' => $free, 'spawn' => $this->accepted(), 'execute' => ['status' => 'running']];
        $data = ['sitename' => 'Yoga am See', 'templateid' => 'blank'];

        try {
            // Without the checkbox the form does not pass and nothing is requested.
            $form = $this->panel_form($data, $answers);
            $this->assertFalse($form->is_validated());
            $this->assertSame(0, $DB->count_records('bookingextension_oneclick_jobs'));

            // With it the site is requested and the acceptance is stored with the version in force.
            $form = $this->panel_form($data + ['acceptterms' => 1], $answers);
            $this->assertTrue($form->is_validated());
            $result = $form->process_dynamic_submission();
            $this->assertSame(
                ['ok' => true, 'message' => '', 'jobid' => 42, 'host' => 'yoga-am-see.sofabooking.com', 'review' => false],
                $result
            );
            $this->assertSame(1, $DB->count_records('bookingextension_oneclick_jobs'));
            $this->assertSame('2027-01', $DB->get_field('bookingextension_oneclick_terms', 'termsversion', ['jobid' => 42]));

            // A refusal of the provisioner comes back as a message, not as an exception.
            $refused = ['check_site_name' => $free, 'spawn' => [409, ['detail' => 'active trial exists']]];
            $form = $this->panel_form(['sitename' => 'Studio', 'templateid' => 'blank', 'acceptterms' => 1], $refused);
            $this->assertTrue($form->is_validated());
            $result = $form->process_dynamic_submission();
            $this->assertFalse($result['ok']);
            $this->assertSame(get_string('error_already_active', 'bookingextension_oneclick'), $result['message']);
        } finally {
            create_instance_dynamic_form::$testcreator = null;
        }
    }

    /**
     * A temporary guest-checkout account cannot open the form of the side panel.
     */
    public function test_panel_form_refuses_guest_checkout_account(): void {
        $user = $this->getDataGenerator()->create_user(['username' => 'guest_abc123']);
        $this->setUser($user);
        role_assign(
            $this->getDataGenerator()->create_role(),
            $user->id,
            \context_system::instance()->id
        );
        assign_capability(
            'bookingextension/oneclick:createinstance',
            CAP_ALLOW,
            $GLOBALS['DB']->get_field('role_assignments', 'roleid', ['userid' => $user->id]),
            \context_system::instance()->id,
            true
        );

        // The access check runs when the form is built for a submission.
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string(
            'err_guest_must_register',
            'bookingextension_oneclick',
            settings_helper::get_register_url()
        ));
        new create_instance_dynamic_form(null, null, 'post', '', [], true, [], true);
    }
}
