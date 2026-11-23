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
 * Division tree manager.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core\division;

/**
 * CRUD operations for the division tree.
 *
 * Uses materialized path (slash-separated ids) for efficient ancestor and
 * descendant queries. Path for a root node is "/id", for deeper nodes
 * "/rootid/.../parentid/id".
 */
class manager {
    /**
     * Create a division. Computes path and depth automatically.
     *
     * @param array $data Must include: institution_id, type_id, name, shortname.
     *                    May include: parent_id, idnumber, description, settings_json, sortorder.
     * @return int New division id
     */
    public static function create(array $data): int {
        global $DB;

        self::validate_required($data, ['institution_id', 'type_id', 'name', 'shortname']);

        $parent = null;
        if (!empty($data['parent_id'])) {
            $parent = $DB->get_record('local_meetinghouse_core_divisions', ['id' => $data['parent_id']], '*', MUST_EXIST);
            if ((int) $parent->institution_id !== (int) $data['institution_id']) {
                throw new \moodle_exception('parentinstitutionmismatch', 'local_meetinghouse_core');
            }
        }

        $now = time();
        $record = (object) $data;
        $record->path = null; // Will be set after insert so we know our id.
        $record->depth = $parent ? ((int) $parent->depth + 1) : 0;
        $record->sortorder = $data['sortorder'] ?? 0;
        $record->timecreated = $now;
        $record->timemodified = $now;

        $id = $DB->insert_record('local_meetinghouse_core_divisions', $record);

        // Now set the path.
        $path = $parent ? $parent->path . '/' . $id : '/' . $id;
        $DB->set_field('local_meetinghouse_core_divisions', 'path', $path, ['id' => $id]);

        return $id;
    }

    /**
     * Update a division. Does not allow changing parent_id; use move() for that.
     *
     * @param int $id
     * @param array $data Fields to update
     */
    public static function update(int $id, array $data): void {
        global $DB;

        unset(
            $data['path'],
            $data['depth'],
            $data['parent_id'],
            $data['institution_id'],
            $data['timecreated']
        );

        $data['id'] = $id;
        $data['timemodified'] = time();
        $DB->update_record('local_meetinghouse_core_divisions', (object) $data);
    }

    /**
     * Delete a division and all its descendants.
     *
     * @param int $id
     */
    public static function delete(int $id): void {
        global $DB;

        $division = $DB->get_record('local_meetinghouse_core_divisions', ['id' => $id], '*', MUST_EXIST);

        $transaction = $DB->start_delegated_transaction();

        // Find all descendants via path prefix.
        $likeprefix = $DB->sql_like_escape($division->path) . '/%';
        $descendantssql = "SELECT id FROM {local_meetinghouse_core_divisions} WHERE " . $DB->sql_like('path', '?');
        $descendants = $DB->get_records_sql($descendantssql, [$likeprefix]);

        foreach ($descendants as $desc) {
            self::delete_single_node($desc->id);
        }
        self::delete_single_node($id);

        $transaction->allow_commit();
    }

    /**
     * Delete a single node without recursing. Also removes associated
     * division_users and clients at this node (clients cascade to null).
     *
     * @param int $id
     */
    private static function delete_single_node(int $id): void {
        global $DB;

        $DB->delete_records('local_meetinghouse_core_division_users', ['division_id' => $id]);
        // Clients at this division will fail FK; caller must decide policy.
        // For now, we prevent deletion if clients exist here.
        if ($DB->record_exists('local_meetinghouse_core_clients', ['division_id' => $id])) {
            throw new \moodle_exception('divisionhasclients', 'local_meetinghouse_core');
        }
        $DB->delete_records('local_meetinghouse_core_divisions', ['id' => $id]);
    }

    /**
     * Move a division to a new parent. Updates path and depth for the moved
     * node and all its descendants.
     *
     * @param int $id Division being moved
     * @param int|null $newparentid New parent id, or null to make it a root
     */
    public static function move(int $id, ?int $newparentid): void {
        global $DB;

        $division = $DB->get_record('local_meetinghouse_core_divisions', ['id' => $id], '*', MUST_EXIST);

        $newparent = null;
        if ($newparentid !== null) {
            $newparent = $DB->get_record('local_meetinghouse_core_divisions', ['id' => $newparentid], '*', MUST_EXIST);
            if ((int) $newparent->institution_id !== (int) $division->institution_id) {
                throw new \moodle_exception('parentinstitutionmismatch', 'local_meetinghouse_core');
            }
            // Prevent moving into own subtree.
            if (strpos($newparent->path . '/', $division->path . '/') === 0) {
                throw new \moodle_exception('cannotmoveintoself', 'local_meetinghouse_core');
            }
        }

        $oldpath = $division->path;
        $newpath = $newparent ? $newparent->path . '/' . $division->id : '/' . $division->id;
        $depthdelta = ($newparent ? (int) $newparent->depth + 1 : 0) - (int) $division->depth;

        $transaction = $DB->start_delegated_transaction();

        // Update the moved node itself.
        $DB->update_record('local_meetinghouse_core_divisions', (object) [
            'id' => $id,
            'parent_id' => $newparentid,
            'path' => $newpath,
            'depth' => (int) $division->depth + $depthdelta,
            'timemodified' => time(),
        ]);

        // Update all descendants. Rewrite prefix of their paths: each path under oldpath/ gets newpath
        // in place of oldpath, and its depth moves by the same delta.
        $oldpathprefix = $oldpath . '/';
        $likepattern = $DB->sql_like_escape($oldpathprefix) . '%';
        $descendants = $DB->get_records_sql(
            "SELECT * FROM {local_meetinghouse_core_divisions} WHERE " . $DB->sql_like('path', '?'),
            [$likepattern]
        );

        foreach ($descendants as $d) {
            $rewrittenpath = $newpath . substr($d->path, strlen($oldpath));
            $DB->update_record('local_meetinghouse_core_divisions', (object) [
                'id' => $d->id,
                'path' => $rewrittenpath,
                'depth' => (int) $d->depth + $depthdelta,
                'timemodified' => time(),
            ]);
        }

        $transaction->allow_commit();
    }

    /**
     * Get a division record by id.
     *
     * @param int $id
     * @return \stdClass|null
     */
    public static function get(int $id): ?\stdClass {
        global $DB;
        $record = $DB->get_record('local_meetinghouse_core_divisions', ['id' => $id]);
        return $record ?: null;
    }

    /**
     * Get all descendants of a node (not including the node itself).
     *
     * @param int $id
     * @return \stdClass[]
     */
    public static function get_descendants(int $id): array {
        global $DB;

        $node = self::get($id);
        if (!$node) {
            return [];
        }

        $likepattern = $DB->sql_like_escape($node->path) . '/%';
        return $DB->get_records_sql(
            "SELECT * FROM {local_meetinghouse_core_divisions} WHERE " . $DB->sql_like('path', '?') .
            " ORDER BY depth ASC, sortorder ASC, name ASC",
            [$likepattern]
        );
    }

    /**
     * Get all ancestors of a node (not including the node itself), nearest first.
     *
     * @param int $id
     * @return \stdClass[]
     */
    public static function get_ancestors(int $id): array {
        global $DB;

        $node = self::get($id);
        if (!$node || empty($node->path)) {
            return [];
        }

        // Path is "/a/b/c/id". Ancestors are /a, /a/b, /a/b/c.
        $parts = array_filter(explode('/', $node->path));
        array_pop($parts); // Remove self.

        $ancestorpaths = [];
        $accum = '';
        foreach ($parts as $part) {
            $accum .= '/' . $part;
            $ancestorpaths[] = $accum;
        }

        if (empty($ancestorpaths)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($ancestorpaths);
        $records = $DB->get_records_sql(
            "SELECT * FROM {local_meetinghouse_core_divisions} WHERE path $insql ORDER BY depth DESC",
            $params
        );
        return array_values($records);
    }

    /**
     * Get children (immediate descendants) of a node. Pass null for roots.
     *
     * @param int $institutionid
     * @param int|null $parentid
     * @return \stdClass[]
     */
    public static function get_children(int $institutionid, ?int $parentid): array {
        global $DB;

        $conditions = ['institution_id' => $institutionid];
        if ($parentid === null) {
            $sql = "SELECT * FROM {local_meetinghouse_core_divisions}
                     WHERE institution_id = ? AND parent_id IS NULL
                  ORDER BY sortorder ASC, name ASC";
            return $DB->get_records_sql($sql, [$institutionid]);
        }
        $conditions['parent_id'] = $parentid;
        return $DB->get_records('local_meetinghouse_core_divisions', $conditions, 'sortorder ASC, name ASC');
    }

    /**
     * Validate that required fields are present in data array.
     *
     * @param array $data
     * @param string[] $required
     * @throws \coding_exception
     */
    private static function validate_required(array $data, array $required): void {
        foreach ($required as $field) {
            if (!isset($data[$field]) || $data[$field] === '' || $data[$field] === null) {
                throw new \coding_exception("Missing required field: $field");
            }
        }
    }
}
