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
 * What the browser test of the settings of issues #181/#182 cannot see (policy-settings.spec.ts). Test sites only.
 *
 *   --prepare            a user without the right to the settings; a German language entry when the site has none
 *                        (only its langconfig - every string the pack would have comes from English, the plugin's
 *                        German strings from the plugin)
 *   --config             the stored values and what the engine reads from them
 *   --unset              unsets both settings (the state of a site that upgrades from before them)
 *   --apply-defaults     what an upgrade does with unset settings: admin_apply_default_settings()
 *   --set-population=N   stores a minimum population as an earlier version could have
 *
 * Prints one JSON line.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->dirroot . '/user/lib.php');

[$options] = cli_get_params(['prepare' => false, 'config' => false, 'unset' => false, 'apply-defaults' => false,
    'set-population' => null]);
$out = [];

if ($options['prepare']) {
    $dir = $CFG->dataroot . '/lang/de';
    if (!file_exists($CFG->dirroot . '/lang/de/langconfig.php') && !file_exists($dir . '/langconfig.php')) {
        check_dir_exists($dir);
        file_put_contents($dir . '/langconfig.php', "<?php\n\$string['thislanguage'] = 'Deutsch';\n"
            . "\$string['thislanguageint'] = 'German';\n\$string['parentlanguage'] = '';\n"
            . "\$string['locale'] = 'de_DE.UTF-8';\n");
        get_string_manager()->reset_caches();
        $out['langcreated'] = true;
    }
    $user = $DB->get_record('user', ['username' => 'policy_nonadmin']);
    if (!$user) {
        $user = (object) ['username' => 'policy_nonadmin', 'auth' => 'manual', 'confirmed' => 1,
            'mnethostid' => $CFG->mnet_localhost_id, 'firstname' => 'Policy', 'lastname' => 'Nonadmin',
            'email' => 'policy_nonadmin@example.com', 'password' => 'Policy!23'];
        $user->id = user_create_user($user, true, false);
    } else {
        update_internal_user_password($user, 'Policy!23');
    }
    $out['nonadmin'] = ['username' => 'policy_nonadmin', 'password' => 'Policy!23'];
}
if ($options['unset']) {
    unset_config('population_minimum', 'local_catquiz');
    unset_config('time_penalty_threshold', 'local_catquiz');
}
if ($options['set-population'] !== null) {
    set_config('population_minimum', (string) $options['set-population'], 'local_catquiz');
}
if ($options['apply-defaults']) {
    // As the upgrade runs it: as the administrator, who sees the whole settings tree.
    \core\session\manager::set_user(get_admin());
    admin_get_root(true, true);
    admin_apply_default_settings(null, false);
}
if ($options['config'] || $options['unset'] || $options['apply-defaults']) {
    $out['stored'] = [
        'population_minimum' => get_config('local_catquiz', 'population_minimum'),
        'time_penalty_threshold' => get_config('local_catquiz', 'time_penalty_threshold'),
    ];
    $out['effective'] = [
        'population' => \local_catquiz\local\population_policy::effective(),
        'timepenalty' => \local_catquiz\local\time_penalty_policy::effective(),
    ];
}
echo json_encode($out) . "\n";
