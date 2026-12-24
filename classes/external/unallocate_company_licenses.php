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
 * External function: auth_moowoodle_unallocate_company_licenses.
 *
 * @package    auth_moowoodle
 * @author     DualCube <admin@dualcube.com>
 * @copyright  2026 DualCube Team(https://dualcube.com)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace auth_moowoodle\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * External function: auth_moowoodle_unallocate_company_licenses.
 *
 * Removes IOMAD license allocations from users, including allocations already in use.
 */
class unallocate_company_licenses extends external_api {
    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'licenses' => new external_multiple_structure(
                new external_single_structure([
                    'licenseid' => new external_value(PARAM_INT, 'License ID'),
                    'userid' => new external_value(PARAM_INT, 'User ID'),
                    'licensecourseid' => new external_value(PARAM_INT, 'License course ID'),
                ]),
                'License allocations to remove'
            ),
        ]);
    }

    /**
     * Remove the requested license allocations.
     *
     * The request is all or nothing: if any entry is invalid, no allocation is removed.
     *
     * @param array $licenses List of licenseid, userid and licensecourseid entries.
     * @return bool True on success.
     */
    public static function execute(array $licenses): bool {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), ['licenses' => $licenses]);

        $context = \core\context\system::instance();
        self::validate_context($context);
        require_capability('block/iomad_company_admin:allocate_licenses', $context);

        $schema = self::get_license_schema();
        $transaction = $DB->start_delegated_transaction();

        foreach ($params['licenses'] as $allocation) {
            self::unallocate_license($allocation, $schema, $context);
        }

        $transaction->allow_commit();

        return true;
    }

    /**
     * Returns description of method result value.
     *
     * @return external_value
     */
    public static function execute_returns(): external_value {
        return new external_value(PARAM_BOOL, 'True if all allocations were removed');
    }

    /**
     * Get the IOMAD license table and column names, which differ between IOMAD releases.
     *
     * @return array Keys: companies, licenses, courses, users (table names) and usercourse (column name).
     * @throws \moodle_exception If IOMAD is not installed.
     */
    private static function get_license_schema(): array {
        global $DB;

        $dbman = $DB->get_manager();

        if ($dbman->table_exists('local_iomad_company_licenses')) {
            return [
                'companies' => 'local_iomad_companies',
                'licenses' => 'local_iomad_company_licenses',
                'courses' => 'local_iomad_company_license_courses',
                'users' => 'local_iomad_company_license_users',
                'usercourse' => 'courseid',
            ];
        }

        if ($dbman->table_exists('companylicense')) {
            return [
                'companies' => 'company',
                'licenses' => 'companylicense',
                'courses' => 'companylicense_courses',
                'users' => 'companylicense_users',
                'usercourse' => 'licensecourseid',
            ];
        }

        throw new \moodle_exception('iomadrequired', 'auth_moowoodle');
    }

    /**
     * Validate and remove a single license allocation, then notify IOMAD.
     *
     * @param array $allocation The licenseid, userid and licensecourseid to unallocate.
     * @param array $schema Table and column names from get_license_schema().
     * @param \core\context\system $context Context the event is triggered in.
     * @throws \invalid_parameter_exception If the entry does not match an existing allocation.
     */
    private static function unallocate_license(array $allocation, array $schema, \core\context\system $context): void {
        global $DB;

        ['licenseid' => $licenseid, 'userid' => $userid, 'licensecourseid' => $courseid] = $allocation;

        $license = $DB->get_record($schema['licenses'], ['id' => $licenseid], 'id, companyid');
        if (!$license) {
            throw new \invalid_parameter_exception("License id=$licenseid does not exist");
        }

        if (!$DB->record_exists($schema['companies'], ['id' => $license->companyid])) {
            throw new \invalid_parameter_exception("Company does not match for license id=$licenseid");
        }

        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0], 'id, suspended');
        if (!$user) {
            throw new \invalid_parameter_exception("User id=$userid does not exist");
        }

        if ($user->suspended) {
            throw new \invalid_parameter_exception("User id=$userid is suspended");
        }

        if (!$DB->record_exists('course', ['id' => $courseid])) {
            throw new \invalid_parameter_exception("Course id=$courseid does not exist");
        }

        if (!$DB->record_exists($schema['courses'], ['licenseid' => $licenseid, 'courseid' => $courseid])) {
            throw new \invalid_parameter_exception("Course id=$courseid is not included in license id=$licenseid");
        }

        // A license can be reissued to the same user and course, so remove the newest allocation, used or not.
        $conditions = ['licenseid' => $licenseid, 'userid' => $userid, $schema['usercourse'] => $courseid];
        $records = $DB->get_records($schema['users'], $conditions, 'id DESC', 'id', 0, 1);
        if (!$records) {
            throw new \invalid_parameter_exception("User id=$userid has no allocation for this license and course");
        }

        $DB->delete_records($schema['users'], ['id' => reset($records)->id]);

        // IOMAD observers unenrol the user, notify them and recalculate the license usage.
        \block_iomad_company_admin\event\user_license_unassigned::create([
            'context' => $context,
            'objectid' => $licenseid,
            'courseid' => $courseid,
            'userid' => $userid,
            'companyid' => $license->companyid,
            'other' => ['licenseid' => $licenseid],
        ])->trigger();
    }
}
