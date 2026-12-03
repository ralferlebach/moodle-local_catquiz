<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Mobile cache definitions.
 *
 * @package    local_catquiz
 * @copyright  2023 Georg Maißer <info@wudnerbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die;

$definitions = [
    'catscales' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'staticacceleration' => true,
        // Issue #169: the list of scales and the index of their hierarchy.
        'staticaccelerationsize' => 2,
        'invalidationevents' => ['changesincatscales'],
    ],
    'testitemstable' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'staticacceleration' => true,
        'staticaccelerationsize' => 1,
        'invalidationevents' => ['changesintestitems'],
    ],
    'studentstatstable' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'staticacceleration' => true,
        'staticaccelerationsize' => 1,
        'invalidationevents' => ['changesintestitems'],
    ],
    'testenvironments' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'staticacceleration' => true,
        'staticaccelerationsize' => 1,
        'invalidationevents' => ['changesintestenvironments'],
    ],
    'catcontexts' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'staticacceleration' => true,
        'staticaccelerationsize' => 1,
        'invalidationevents' => ['changesincatcontexts'],
    ],
    // Issue #177: within a request, the working states known to be current (progress::is_current()) - one read of the
    // head per attempt and request, not one per load.
    'progresscurrent' => [
        'mode' => cache_store::MODE_REQUEST,
        'simplekeys' => true,
        'simpledata' => true,
    ],
    'adaptivequizattempt' => [
        'mode' => cache_store::MODE_SESSION,
        'simplekeys' => true,
        'staticacceleration' => true,
        'staticaccelerationsize' => 1,
        'invalidationevents' => ['changesinadaptivequizattempt'],
    ],
    'eventlogtable' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'staticacceleration' => true,
        'staticaccelerationsize' => 1,
        'invalidationevents' => ['changesineventlog'],
    ],
    'quizattempts' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'staticacceleration' => true,
        'staticaccelerationsize' => 1,
        'invalidationevents' => ['changesinquizattempts'],
    ],
    'teststrategies' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'staticacceleration' => true,
        'staticaccelerationsize' => 1,
        'invalidationevents' => ['changesinteststrategies'],
    ],
    'cattest_active_scales' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'staticacceleration' => true,
        'staticaccelerationsize' => 1,
        'invalidationevents' => [
            'changesincatscales',
            'changesinquizsettings',
            'changesintestitems',
            ],
    ],
    'catscales_num_items' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'staticacceleration' => true,
        'staticaccelerationsize' => 1,
        'invalidationevents' => [
            'changesincatscales',
            'changesinquizsettings',
            'changesintestitems',
            ],
    ],
    // Issue #146: the runtime item pool of a CAT test - the same for everybody, without the statistics of a
    // person. Its key carries the revision of the pool (runtimepoolrevision): a change of items, parameters or
    // scales sets a new revision for the pools it touches, and only those are built anew - nothing is purged. The
    // usage numbers in it (answers in the CAT context, for piloting and balancing) are at most ten minutes old;
    // changes in the question bank without an event (a question hidden or made a draft) are taken in after the same
    // time.
    'runtimepool' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'staticacceleration' => true,
        'staticaccelerationsize' => 2,
        'ttl' => 600,
    ],
    // Issue #146: the revisions of the runtime pools (local_catquiz\local\pool_revision) - a few short tokens per
    // context and root scale. The plugin's own changes set new tokens for what they touch; the events still clear
    // them all, for whoever triggers only those.
    // Issue #180: no static acceleration. The loader of a pool compares the revision before and after the load, and a
    // request that waited for the loader computes the key again: both must see a change made by another process
    // meanwhile. The static acceleration kept the token of the start of the request for its whole run.
    'runtimepoolrevision' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'invalidationevents' => [
            'changesincatscales',
            'changesintestitems',
            'changesinitemparams',
        ],
    ],
    // Issue #161: no static acceleration. With a size of 1, every read of another scale's list pushed the last one
    // out, and every read from the store was serialized again into the acceleration (18 % of a follow-up question
    // at 2,420 items). Without it a read unserializes once and the request holds no extra copy.
    'catquiz_item_params' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'staticacceleration' => false,
        'invalidationevents' => [
            'changesincatscales',
            'changesintestitems',
            'changesinitemparams',
            ],
    ],
];
