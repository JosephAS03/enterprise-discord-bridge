<?php
if (!defined('ABSPATH')) {
    exit;
}

trait EDB_Server_Membership {
    protected function parse_server_membership_rules($text) {
        $rules = array();
        foreach (preg_split('/\R/', (string) $text) as $index => $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '#') === 0) {
                continue;
            }
            $error = new WP_Error('edb_invalid_membership_rule', sprintf('Invalid server membership rule on line %d.', $index + 1));
            if (!preg_match('/^([1-9][0-9]{4,19})\s*=\s*(.+)\z/', $line, $match)) {
                return $error;
            }
            $conditions = array();
            foreach (explode('&', $match[2]) as $condition) {
                $condition = trim($condition);
                if (preg_match('/^(path|group|location|project|title|user)\s*:\s*([1-9][0-9]*)\z/i', $condition, $parts)
                    || preg_match('/^(role)\s*:\s*([a-z0-9_-]+)\z/i', $condition, $parts)) {
                    $conditions[] = array(strtolower($parts[1]), strtolower($parts[2]));
                } else {
                    return $error;
                }
            }
            $rules[$match[1]][] = $conditions;
        }
        return $rules;
    }

    protected function server_membership_rule_match($rules, $user, &$facts) {
        $taxonomies = array(
            'path' => array('eum_job_path', true),
            'group' => array('eum_user_group', false),
            'location' => array('eum_location', true),
            'project' => array('eum_project', false),
        );
        $unknown = false;
        foreach ($rules as $conditions) {
            $rule_match = true;
            foreach ($conditions as list($type, $value)) {
                if (!array_key_exists($type, $facts)) {
                    if (isset($taxonomies[$type])) {
                        list($taxonomy, $include_ancestors) = $taxonomies[$type];
                        $ids = $this->user_taxonomy_term_ids($user->ID, $taxonomy, $include_ancestors, $lookup_failed, false);
                        $facts[$type] = $lookup_failed ? null : array_map('strval', $ids);
                    } elseif ($type === 'title') {
                        $facts[$type] = post_type_exists('eum_job_title') ? array((string) $this->user_job_title_id($user->ID)) : null;
                    } elseif ($type === 'role') {
                        $facts[$type] = array_map('strtolower', (array) $user->roles);
                    } else {
                        $facts[$type] = array((string) $user->ID);
                    }
                }

                if ($facts[$type] === null) {
                    $rule_match = null;
                } elseif (!in_array($value, $facts[$type], true)) {
                    $rule_match = false;
                    break;
                }
            }
            if ($rule_match === true) {
                return true;
            }
            $unknown = $unknown || $rule_match === null;
        }
        return $unknown ? null : false;
    }

    /**
     * Serialize rule changes and manual adds for the same portal account.
     * The database releases the lock if the request terminates unexpectedly.
     */
    protected function with_server_membership_lock($user_id, $callback) {
        global $wpdb;
        $name = 'edb-discord-membership-' . md5(DB_NAME . '|' . $wpdb->usermeta . '|' . $user_id);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name)) !== '1') {
            return new WP_Error('edb_membership_busy', 'The membership sync is busy. Try again shortly.');
        }
        try {
            wp_cache_delete($user_id, 'user_meta');
            return $callback();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    protected function server_membership_records($user_id) {
        $records = get_user_meta($user_id, self::RULE_SERVER_MEMBERSHIPS_META, true);
        return is_array($records) ? $records : array();
    }

    protected function store_server_membership_record($user_id, &$records, $key, $joined_at = '') {
        if (($records[$key] ?? '') === $joined_at) {
            return true;
        }
        $updated = $records;
        if ($joined_at === '') {
            unset($updated[$key]);
        } else {
            $updated[$key] = $joined_at;
        }
        $saved = $updated
            ? update_user_meta($user_id, self::RULE_SERVER_MEMBERSHIPS_META, $updated)
            : delete_user_meta($user_id, self::RULE_SERVER_MEMBERSHIPS_META);
        if ($saved) {
            $records = $updated;
        }
        return (bool) $saved;
    }

    protected function discord_join_timestamp($member) {
        $joined_at = is_array($member) ? ($member['joined_at'] ?? '') : '';
        if (!is_string($joined_at) || $joined_at === '') {
            return '';
        }
        try {
            return (new DateTimeImmutable($joined_at))->format('U.u');
        } catch (Exception $e) {
            return '';
        }
    }

    protected function add_discord_member_request($user_id, $server_id, $discord_id) {
        if (!$this->user_has_guild_join_scope($user_id)) {
            return array('code' => 0);
        }
        $access = $this->get_user_access_token($user_id);
        if (!$access) {
            return array('code' => 0);
        }
        return $this->discord_api('PUT', '/guilds/' . $server_id . '/members/' . $discord_id, array('access_token' => $access), true);
    }

    protected function add_discord_member_manually($user_id, $server_id) {
        $result = $this->with_server_membership_lock($user_id, function() use ($user_id, $server_id) {
            $discord_id = (string) get_user_meta($user_id, 'edb_discord_user_id', true);
            if (!preg_match('/^[1-9][0-9]{4,19}\z/', $discord_id)) {
                return new WP_Error('edb_invalid_member', 'That portal account is no longer linked to Discord.');
            }

            $response = $this->add_discord_member_request($user_id, $server_id, $discord_id);
            if (!in_array((int) $response['code'], array(201, 204), true)) {
                return new WP_Error('edb_join_failed', 'Discord could not add that account. Check the bot, destination server, and the member’s Discord authorization.');
            }

            $records = $this->server_membership_records($user_id);
            $key = $server_id . ':' . $discord_id;
            if (!$this->store_server_membership_record($user_id, $records, $key)) {
                return new WP_Error('edb_membership_save_failed', 'The member is in Discord, but the portal could not save the manual membership override.');
            }
            return true;
        });
        if ($result === true) {
            $this->refresh_user_guild_cache($user_id);
        }
        return $result;
    }

    protected function reconcile_server_memberships($user_id, $rules) {
        if (is_wp_error($rules)) {
            return false;
        }
        if (!$rules && !$this->server_membership_records($user_id)) {
            return true;
        }
        $result = $this->with_server_membership_lock($user_id, function() use ($user_id, $rules) {
            return $this->reconcile_locked_server_memberships($user_id, $rules);
        });
        return $result === true;
    }

    protected function reconcile_locked_server_memberships($user_id, $rules) {
        $user = get_userdata($user_id);
        if (!$user) {
            return false;
        }
        $discord_id = (string) get_user_meta($user_id, 'edb_discord_user_id', true);
        $active = preg_match('/^[1-9][0-9]{4,19}\z/', $discord_id)
            && $this->user_employment_status($user_id) !== 'terminated';
        $records = $this->server_membership_records($user_id);
        $facts = array();
        $ok = true;
        $wanted = array();
        if ($active) {
            foreach ($rules as $server_id => $alternatives) {
                $wanted[$server_id . ':' . $discord_id] = $this->server_membership_rule_match($alternatives, $user, $facts);
            }
        }

        foreach (array_unique(array_merge(array_keys($records), array_keys($wanted))) as $key) {
            if (!preg_match('/^([1-9][0-9]{4,19}):([1-9][0-9]{4,19})\z/', $key, $ids)) {
                continue;
            }
            list(, $server_id, $member_id) = $ids;
            $matches = array_key_exists($key, $wanted) ? $wanted[$key] : false;
            $owned = $records[$key] ?? '';
            if ($matches === null) {
                $ok = false;
                continue;
            }
            if (!$matches && $owned === '') {
                continue;
            }

            $member = $this->get_guild_member($server_id, $member_id, $status, $api_code);
            if ($status === 404 && $api_code === 10007) {
                $joined_at = '';
                if ($matches && $this->user_has_guild_join_scope($user_id)) {
                    $response = $this->add_discord_member_request($user_id, $server_id, $member_id);
                    $code = (int) $response['code'];
                    if ($code === 201) {
                        $joined_at = $this->discord_join_timestamp($response['body'] ?? array());
                        $ok = $ok && $joined_at !== '';
                    } elseif ($code !== 204) {
                        $ok = false;
                    }
                }
                $ok = $this->store_server_membership_record($user_id, $records, $key, $joined_at) && $ok;
                continue;
            }
            if ($status !== 200 || !$member) {
                $ok = false;
                continue;
            }
            if ($owned === '') {
                continue;
            }
            $joined_at = $this->discord_join_timestamp($member);
            if ($joined_at === '') {
                $ok = false;
                continue;
            }
            if ($joined_at !== $owned) {
                // A later join starts a new membership that the rule does not own.
                $ok = $this->store_server_membership_record($user_id, $records, $key) && $ok;
                continue;
            }
            if (!$matches) {
                $response = $this->discord_api('DELETE', '/guilds/' . $server_id . '/members/' . $member_id);
                $code = (int) $response['code'];
                if ($code === 204 || ($code === 404 && (int) ($response['body']['code'] ?? 0) === 10007)) {
                    $ok = $this->store_server_membership_record($user_id, $records, $key) && $ok;
                } else {
                    $ok = false;
                }
            }
        }

        return $ok;
    }
}
