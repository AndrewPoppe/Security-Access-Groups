<?php

namespace YaleREDCap\SecurityAccessGroups;

class APIHandler
{
    private $module;
    private $post;
    private $token;
    private $data;
    private $originalRights = [];
    private $badRights = [];
    private $requestHandled = false;
    private $projectId;
    private $user;
    private $action;
    public function __construct(SecurityAccessGroups $module, array $post)
    {
        $this->module = $module;
        $this->post   = $post;
        $this->token  = $this->module->framework->sanitizeAPIToken($this->post['token']);
        $this->action = htmlspecialchars($this->post['content']);
    }

    public function handleRequest()
    {
        $this->data = $this->decodeData();
        if ( !is_array($this->data) ) {
            $this->module->log('Error Processing API Import', [ 'error' => 'The imported data could not be decoded' ]);
            $this->blockUncheckedImport();
            $this->requestHandled = true;
            return;
        }

        switch ($this->post['content']) {
            case 'userRoleMapping':
                $this->module->log('Processing API Role Mapping Import');
                $this->checkApiUserRoleMapping();
                break;
            case 'userRole':
                $this->module->log('Processing API Role Import');
                $this->checkUserRoles();
                break;
            case 'user':
                $this->module->log('Processing API User Import');
                $this->checkUsers();
                break;
            default:
                break;
        }

        $this->requestHandled = true;
    }

    /**
     * Decode the imported data the same way the REDCap API does for the requested format,
     * so that XML and CSV imports are checked as well as JSON
     * @return array|null null if the data could not be decoded
     */
    private function decodeData() : ?array
    {
        $data = removeBOM($this->post['data'] ?? '');
        // REDCap defaults to XML (CSV when an authkey is used) and treats unknown formats as XML
        $format = $this->post['format'] ?? (isset($this->post['authkey']) ? 'csv' : 'xml');
        switch ( $format ) {
            case 'json':
                $decoded = json_decode($data, true);
                break;
            case 'csv':
                $data    = str_replace([ '&#10;', '&#13;', '&#13;&#10;' ], [ "\n", "\r", "\r\n" ], $data);
                $decoded = [];
                foreach ( csvToArray($data) as $item ) {
                    $decoded[] = $this->expandCsvFormRights($item);
                }
                break;
            case 'odm':
                // REDCap does not import users or roles as ODM
                $decoded = null;
                break;
            default:
                $decoded = $this->decodeXml($data);
                break;
        }
        return is_array($decoded) ? $decoded : null;
    }

    private function decodeXml(string $data) : ?array
    {
        $rootElements = [ 'user' => 'users', 'userRole' => 'userRoles', 'userRoleMapping' => 'items' ];
        $rootElement  = $rootElements[$this->action] ?? '';
        $xml          = \Records::xmlDecode(html_entity_decode($data, ENT_QUOTES));
        $items        = $xml[$rootElement]['item'] ?? null;
        if ( !is_array($items) ) {
            return null;
        }
        $items = isset($items[0]) ? $items : [ $items ];
        return $this->removeEmptyXmlElements($items);
    }

    /**
     * Empty XML elements decode as empty arrays, which REDCap never treats as granting a right
     * @param array $values
     * @return array
     */
    private function removeEmptyXmlElements(array $values) : array
    {
        foreach ( $values as $key => $value ) {
            if ( $value === [] ) {
                unset($values[$key]);
            } elseif ( is_array($value) ) {
                $values[$key] = $this->removeEmptyXmlElements($value);
            }
        }
        return $values;
    }

    /**
     * CSV imports list form-level rights as "form:right" pairs
     * @param array $item
     * @return array
     */
    private function expandCsvFormRights(array $item) : array
    {
        foreach ( [ 'forms', 'forms_export' ] as $key ) {
            if ( isset($item[$key]) && $item[$key] != '' ) {
                $forms = [];
                foreach ( explode(',', $item[$key]) as $thisPair ) {
                    list( $thisForm, $thisRight ) = explode(':', $thisPair, 2);
                    $forms[$thisForm]             = $thisRight;
                }
                $item[$key] = $forms;
            }
        }
        return $item;
    }

    /**
     * If the rights in an import could not be checked, block it rather than let it through unchecked
     */
    private function blockUncheckedImport() : void
    {
        $this->badRights = [ 'error' => 'Security Access Groups could not check the user rights in this import, so it was not processed.' ];
    }

    public function shouldProcess()
    {
        $rights          = $this->getUserRightsFromToken() ?? [];
        $this->projectId = $rights['project_id'];
        $this->user      = $rights['username'];

        $prefix                   = $this->module->getModuleDirectoryPrefix();
        $isModuleEnabledInProject = (bool) $this->module->isModuleEnabled($prefix, $this->projectId);
        $isApiUserRightsMethod    = in_array($this->action, [ 'user', 'userRole', 'userRoleMapping' ], true);
        $dataImported             = isset($this->post['data']);

        return $isModuleEnabledInProject && $isApiUserRightsMethod && $dataImported;
    }

    public function getBadRights()
    {
        if ( !$this->requestHandled ) {
            $this->handleRequest();
        }
        return $this->badRights;
    }

    public function shouldAllowImport()
    {
        if ( !$this->requestHandled ) {
            $this->handleRequest();
        }
        return empty($this->badRights);
    }

    private function getUserRightsFromToken()
    {
        $sql    = "SELECT * FROM redcap_user_rights WHERE api_token = ?";
        $rights = [];
        try {
            $result = $this->module->query($sql, [ $this->token ]);
            $rights = $result->fetch_assoc();
        } catch ( \Throwable $e ) {
            $this->module->log('Error getting user rights from API token', [ 'error' => $e->getMessage() ]);
        } finally {
            return $this->module->framework->escape($rights);
        }
    }

    private function checkApiUserRoleMapping()
    {
        try {
            $badRights = [];
            foreach ( $this->data as $this_assignment ) {
                $username       = $this_assignment['username'];
                $sagUser        = new SAGUser($this->module, $username);
                $uniqueRoleName = $this_assignment['unique_role_name'];
                if ( $uniqueRoleName == '' ) {
                    continue;
                }
                $role   = new Role($this->module, null, $uniqueRoleName);
                $roleId = $role->getRoleId();
                if ( empty($roleId) ) {
                    continue;
                }
                $roleName         = $role->getRoleName();
                $roleRights       = $role->getRoleRights($this->projectId);
                $acceptableRights = $sagUser->getAcceptableRights();
                $rightsChecker    = new RightsChecker($this->module, [
                    'rightsToCheck'    => $roleRights,
                    'acceptableRights' => $acceptableRights,
                    'projectId'       => $this->projectId
                ]);
                $theseBadRights   = $rightsChecker->checkRights();
                // We ignore expired users
                $userExpired = $sagUser->isUserExpired($this->projectId);
                if ( !empty($theseBadRights) && !$userExpired ) {
                    $badRights[$roleName] = $theseBadRights;
                }
            }
            $this->badRights      = $badRights;
            $this->originalRights = $this->data;
        } catch ( \Throwable $e ) {
            $this->module->log('Error Processing API User Role Mapping Import', [ 'error' => $e->getMessage() ]);
            $this->blockUncheckedImport();
        }
    }

    private function handleFormsViewing($rights)
    {
        if ( isset($rights['forms']) && $rights['forms'] != '' ) {
            foreach ( $rights['forms'] as $thisForm => $thisRight ) {
                $rights['form-' . $thisForm] = $thisRight;
            }
            unset($rights['forms']);
        }
        return $rights;
    }

    private function handleFormsExport($rights)
    {
        if ( isset($rights['forms_export']) && $rights['forms_export'] != '' ) {
            foreach ( $rights['forms_export'] as $thisForm => $thisRight ) {
                $rights['export-form-' . $thisForm] = $thisRight;
            }
            unset($rights['forms_export']);
        }
        return $rights;
    }

    private function filterRights($rights)
    {
        return array_filter($rights, function ($value) {
            return $value != 0;
        });
    }

    private function checkUsersInRole($usersInRole, $thisRole)
    {
        $theseBadRights = [];
        foreach ( $usersInRole as $username ) {
            $sagUser          = new SAGUser($this->module, $username);
            $acceptableRights = $sagUser->getAcceptableRights();
            $rightsChecker    = new RightsChecker($this->module, [
                'rightsToCheck'    => $thisRole,
                'acceptableRights' => $acceptableRights,
                'projectId'       => $this->projectId,
                'checkAllRights'  => true
            ]);
            $userBadRights    = $rightsChecker->checkRights();
            // We ignore expired users
            $userExpired = $sagUser->isUserExpired($this->projectId);
            if ( !empty($userBadRights) && !$userExpired ) {
                $theseBadRights[$username] = $userBadRights;
            }
        }
        return $theseBadRights;
    }

    private function checkUserRoles()
    {
        try {
            $badRights            = [];
            $this->originalRights = \UserRights::getRoles($this->projectId);
            foreach ( $this->data as $thisRole ) {
                $roleLabel      = $thisRole['role_label'];
                $uniqueRoleName = trim($thisRole['unique_role_name'] ?? '');
                // A new role has no users in it yet, so there is nothing to check
                if ( $uniqueRoleName === '' ) {
                    continue;
                }
                $role        = new Role($this->module, null, $uniqueRoleName);
                $usersInRole = $role->getUsersInRole($this->projectId);
                $thisRole    = $this->handleFormsViewing($thisRole);
                $thisRole    = $this->handleFormsExport($thisRole);
                $thisRole    = $this->filterRights($thisRole);

                $theseBadRights = $this->checkUsersInRole($usersInRole, $thisRole);
                if ( !empty($theseBadRights) ) {
                    $badRights[$roleLabel] = $theseBadRights;
                }
            }
            $this->badRights = $badRights;
        } catch ( \Throwable $e ) {
            $this->module->log('Error Processing API User Role Import', [ 'error' => $e->getMessage() ]);
            $this->blockUncheckedImport();
        }
    }

    private function checkUsers()
    {
        try {
            $badRights = [];
            foreach ( $this->data as $thisUser ) {
                $username = $thisUser['username'];
                $sagUser  = new SAGUser($this->module, $username);
                $thisUser = $this->handleFormsViewing($thisUser);
                $thisUser = $this->handleFormsExport($thisUser);
                $thisUser = $this->filterRights($thisUser);

                $acceptableRights = $sagUser->getAcceptableRights();
                $rightsChecker    = new RightsChecker($this->module, [
                    'rightsToCheck'    => $thisUser,
                    'acceptableRights' => $acceptableRights,
                    'projectId'       => $this->projectId,
                    'checkAllRights'  => true
                ]);
                $theseBadRights   = $rightsChecker->checkRights();

                // We ignore expired users, unless the request unexpires them
                $userExpired         = $sagUser->isUserExpired($this->projectId);
                $requestedExpiration = urldecode($thisUser['expiration']);
                $requestedExpiration = \DateTimeRC::format_ts_to_ymd($requestedExpiration);

                // This import is requesting the user be expired
                if ( !empty($requestedExpiration) && strtotime($requestedExpiration) < strtotime('today') ) {
                    $userExpired = true;
                }

                $expirationDateInFuture = strtotime($requestedExpiration) >= strtotime('today');
                $requestedUnexpired     = empty($requestedExpiration) || $expirationDateInFuture;
                $ignore                 = $userExpired && !$requestedUnexpired;

                if ( !empty($theseBadRights) && !$ignore ) {
                    $badRights[$username] = $theseBadRights;
                } else {

                    $this->originalRights[] = [
                        'username' => $username,
                        'rights'   => $sagUser->getCurrentRights($this->projectId)
                    ];
                }
            }
            $this->badRights = $badRights;
        } catch ( \Throwable $e ) {
            $this->module->log('Error Processing API User Import', [ 'error' => $e->getMessage() ]);
            $this->blockUncheckedImport();
        }
    }

    public function getApiRequestInfo()
    {
        return [ $this->action, $this->projectId, $this->user, $this->originalRights ];
    }

    private function logApiUser()
    {
        foreach ( $this->originalRights as $theseOriginalRights ) {
            $username   = $theseOriginalRights['username'];
            $sagUser    = new SAGUser($this->module, $username);
            $oldRights  = $theseOriginalRights['rights'] ?? [];
            $newUser    = empty($oldRights);
            $newRights  = $sagUser->getCurrentRights($this->projectId);
            $changes    = json_encode(array_diff_assoc($newRights, $oldRights), JSON_PRETTY_PRINT);
            $changes    = $changes === '[]' ? 'None' : $changes;
            $dataValues = "user = '" . $username . "'\nchanges = " . $changes;
            if ( $newUser ) {
                $event       = 'INSERT';
                $description = 'Add user';
            } else {
                $event       = 'UPDATE';
                $description = 'Edit user';
            }
            $logTable   = $this->module->framework->getProject($this->projectId)->getLogTable();
            $sql        = "SELECT log_event_id, data_values FROM $logTable WHERE project_id = ? AND user = ? AND page = 'api/index.php' AND object_type = 'redcap_user_rights' AND pk = ? AND event = ? AND TIMESTAMPDIFF(SECOND,ts,NOW()) <= 10 ORDER BY ts DESC";
            $params     = [ $this->projectId, $this->user, $username, $event ];
            $result     = $this->module->framework->query($sql, $params);
            $logRow     = $result->fetch_assoc();
            $logEventId = intval($logRow['log_event_id'] ?? 0);
            if ( $logEventId != 0 ) {
                $this->module->framework->query("UPDATE $logTable SET data_values = ? WHERE log_event_id = ?", [ LogDataValues::keepRightsSnapshot($dataValues, $logRow['data_values']), $logEventId ]);
            } else {
                \Logging::logEvent(
                    '',
                    'redcap_user_rights',
                    $event,
                    $username,
                    $dataValues,
                    $description,
                    '',
                    '',
                    '',
                    true,
                    null,
                    null,
                    false
                );
            }
        }
    }

    private function logApiUserRole()
    {
        $newRights = \UserRights::getRoles($this->projectId);
        foreach ( $newRights as $role_id => $role ) {
            $oldRights  = $this->originalRights[$role_id] ?? [];
            $newRole    = empty($oldRights);
            $roleLabel  = $role['role_name'];
            $changes    = json_encode(array_diff_assoc($role, $oldRights), JSON_PRETTY_PRINT);
            $changes    = $changes === '[]' ? 'None' : $changes;
            $dataValues = "role = '" . $roleLabel . "'\nchanges = " . $changes;
            $logTable   = $this->module->framework->getProject($this->projectId)->getLogTable();

            if ( $newRole ) {
                $description    = 'Add role';
                $event          = 'INSERT';
                $origDataValues = "role = '" . $roleLabel . "'";
                $objectType     = 'redcap_user_rights';
                // REDCap 17.5.10+ logs the new role's ID as the pk and appends a rights snapshot to the details
                $sql            = "SELECT log_event_id, data_values FROM $logTable WHERE project_id = ? AND user = ? AND page = 'api/index.php' AND object_type = 'redcap_user_rights' AND (pk IS NULL OR pk = ?) AND event = 'INSERT' AND (data_values = ? OR data_values LIKE ?) AND TIMESTAMPDIFF(SECOND,ts,NOW()) <= 10 ORDER BY ts DESC";
                $params         = [ $this->projectId, $this->user, $role_id, $origDataValues, LogDataValues::escapeLike($origDataValues) . ",\nrights = %" ];
            } else {
                $description = 'Edit role';
                $event       = 'update';
                $objectType  = 'redcap_user_roles';
                $sql         = "SELECT log_event_id, data_values FROM $logTable WHERE project_id = ? AND user = ? AND page = 'api/index.php' AND object_type = 'redcap_user_roles' AND pk = ? AND event = 'UPDATE' AND TIMESTAMPDIFF(SECOND,ts,NOW()) <= 10 ORDER BY ts DESC";
                $params      = [ $this->projectId, $this->user, $role_id ];
            }

            $result     = $this->module->framework->query($sql, $params);
            $logRow     = $result->fetch_assoc();
            $logEventId = intval($logRow['log_event_id'] ?? 0);
            if ( $logEventId != 0 ) {
                $this->module->framework->query("UPDATE $logTable SET data_values = ? WHERE log_event_id = ?", [ LogDataValues::keepRightsSnapshot($dataValues, $logRow['data_values']), $logEventId ]);
            } else {
                \Logging::logEvent(
                    '',
                    $objectType,
                    $event,
                    $role_id,
                    $dataValues,
                    $description,
                    '',
                    '',
                    '',
                    true,
                    null,
                    null,
                    false
                );
            }
        }
    }

    private function logApiUserRoleMapping()
    {
        foreach ( $this->originalRights as $mapping ) {
            $username       = $mapping['username'];
            $uniqueRoleName = $mapping['unique_role_name'];
            $role           = new Role($this->module, null, $uniqueRoleName);
            $roleLabel      = $role->getRoleName();

            $logTable   = $this->module->framework->getProject($this->projectId)->getLogTable();
            $sql        = "SELECT log_event_id, data_values FROM $logTable WHERE project_id = ? AND user = ? AND page = 'api/index.php' AND object_type = 'redcap_user_rights' AND pk = ? AND event = 'INSERT' AND TIMESTAMPDIFF(SECOND,ts,NOW()) <= 10 ORDER BY ts DESC";
            $params     = [ $this->projectId, $this->user, $username ];
            $result     = $this->module->framework->query($sql, $params);
            $logRow     = $result->fetch_assoc();
            $logEventId = intval($logRow['log_event_id'] ?? 0);

            $dataValues = "user = '" . $username . "'\nrole = '" . $roleLabel . "'\nunique_role_name = '" . $uniqueRoleName . "'";

            if ( $logEventId != 0 ) {
                $this->module->framework->query("UPDATE $logTable SET data_values = ? WHERE log_event_id = ?", [ LogDataValues::keepRightsSnapshot($dataValues, $logRow['data_values']), $logEventId ]);
            } else {
                \Logging::logEvent(
                    '',
                    'redcap_user_rights',
                    'INSERT',
                    $username,
                    $dataValues,
                    'Assign user to role',
                    '',
                    '',
                    '',
                    true,
                    null,
                    null,
                    false
                );
            }
        }
    }

    public function logApi()
    {
        ob_start(function ($str) {

            if ( strpos($str, '{"error":') === 0 ) {
                $this->module->framework->log('api_failed');
                return $str;
            }
            if ( $this->action === 'user' ) {
                $this->logApiUser();
            } elseif ( $this->action === 'userRole' ) {
                $this->logApiUserRole();
            } elseif ( $this->action === 'userRoleMapping' ) {
                $this->logApiUserRoleMapping();
            }
            return $str;
        }, 0, PHP_OUTPUT_HANDLER_FLUSHABLE);
    }
}