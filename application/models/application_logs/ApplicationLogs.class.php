<?php

/**
 * Application logs manager class
 *
 * @author Ilija Studen <ilija.studen@gmail.com>
 */
class ApplicationLogs extends BaseApplicationLogs {

	const ACTION_ADD         = 'add';
	const ACTION_UPLOAD      = 'upload';
	const ACTION_EDIT        = 'edit';
	const ACTION_DELETE      = 'delete';
	const ACTION_TRASH       = 'trash';
	const ACTION_UNTRASH     = 'untrash';
	const ACTION_CLOSE       = 'close';
	const ACTION_OPEN        = 'open';
	const ACTION_SUBSCRIBE   = 'subscribe';
	const ACTION_UNSUBSCRIBE = 'unsubscribe';
	const ACTION_COMMENT     = 'comment';
	const ACTION_LINK     	 = 'link';
	const ACTION_UNLINK      = 'unlink';
	const ACTION_LOGIN       = 'login';
	const ACTION_LOGOUT      = 'logout';
	const ACTION_ARCHIVE     = 'archive';
	const ACTION_UNARCHIVE   = 'unarchive';
	const ACTION_MOVE        = 'move';
	const ACTION_COPY        = 'copy';
	const ACTION_READ        = 'read';
	const ACTION_DOWNLOAD    = 'download';
	const ACTION_CHECKOUT    = 'checkout';
	const ACTION_CHECKIN     = 'checkin';
	const ACTION_RELATION_ADDED = 'relation_added';
	const ACTION_RELATION_EDITED = 'relation_edited';
	const ACTION_RELATION_REMOVED = 'relation_removed';
    const ACTION_MADE_SEVERAL_CHANGES     = 'made several changes';
	const ACTION_PRINT = 'print';
	const ACTION_MARK_AS_SPAM = 'mark_as_spam';
	const ACTION_UNMARK_AS_SPAM = 'unmark_as_spam';
	const ACTION_FORWARD = 'forward';
	const ACTION_REPLY = 'reply';
	const ACTION_REPLY_ALL = 'reply_all';	
	
	/**
	 * Create new log entry and return it
	 *
	 * Delete actions are automatically marked as silent if $is_silent value is not provided (not NULL)
	 *
	 * @param ApplicationDataObject $object
	 * @param Project $project
	 * @param DataManager $manager
	 * @param boolean $save Save log object before you save it
	 * @return ApplicationLog
	 */
	static function createLog($object, $action = null, $is_private = false, $is_silent = null, $save = true, $log_data = '', $exclude_contacts_ids = null, $isMailRule = false, $private_related_logs = false) {
		
		$object_differences = null;
		if ($action == ApplicationLogs::ACTION_ADD || isset($object->old_content_object) && $object->old_content_object instanceof ContentDataObject) {
			if ($action == ApplicationLogs::ACTION_ADD) {
				$class_name = $object->manager()->getItemClass();
				$object->old_content_object = new $class_name;
			}
			$object_differences = ApplicationLogDetails::calculateSavedObjectDifferences($object, $object->old_content_object);
		}

		if (!empty($_REQUEST)) {
			// get all the request parameters and store them
			$full_request = var_export($_REQUEST, true);
			$request_channel = array_var($_REQUEST, 'req_channel', '');
			if ($request_channel == '') {
				$request_channel = debug_backtrace()[1]['function']; // if we dont have a request channel, at least save the calling function name
			}
		} else {
			// we are inside a script execution like cron.php or any data import script => get the full trace of the execution
			$full_request = get_back_trace();
			$request_channel = 'script';
		}
		
		$args = array (
			'action' => &$action,
			'is_private' => &$is_private,
			'is_silent' => &$is_silent,
			'save' => &$save,
			'log_data' => &$log_data
		);
		/**
		 * Modify log and notification parameters before creating the application log registry
		 */
		Hook::fire('application_logs_create', $object, $args);
		
		if(is_null($action)) {
			$action = self::ACTION_ADD;
		} // if
		if(!self::isValidAction($action)) {
			throw new Error("'$action' is not valid log action");
		} // if
		if($object instanceof TemplateTask || $object instanceof TemplateMilestone){
			$is_silent = true;
		}
		if(is_null($is_silent)) {
			$is_silent = $action == self::ACTION_DELETE;
		} else {
			$is_silent = (boolean) $is_silent;
		} // if
		
		$log = new ApplicationLog();
		if (logged_user() instanceof Contact) {
			$log->setTakenById(logged_user()->getId());
		} else {
			$log->setTakenById(0);
		}
		if ($object instanceof ContentDataObject) {
			$log->setRelObjectId($object->getObjectId());
			$log->setObjectName($object->getObjectName());
		}
		if ($object instanceof Member) {
			$log->setMemberId($object->getId());
			$log->setRelObjectId($object->getObjectId());
			$log->setObjectName($object->getDisplayName());
		}
		if($isMailRule) {
			$log->setIsMailRule(true);
		}
		
		$log->setAction($action);
		$log->setIsPrivate($is_private);
		$log->setIsSilent($is_silent);
		$log->setLogData($log_data);

		$log->setFullRequest($full_request);
		$log->setRequestChannel($request_channel);
		
		if($save) {
			$log->save();
			
			if ($object_differences && count($object_differences) > 0) {
				ApplicationLogDetails::saveObjectDifferences($log, $object_differences, $private_related_logs);
			}
		} // if

		if (!$is_silent) {
			try {
				Notifier::notifyAction($object, $action, $log_data, $exclude_contacts_ids, $log);
			} catch (Exception $ex) {
				Logger::log($ex->getMessage());
			}
		}
		
		return $log;
	} // createLog

	
	/**
	 * Check if specific action is valid
	 *
	 * @param string $action
	 * @return boolean
	 */
	static function isValidAction($action) {
		static $valid_actions = null;

		if(!is_array($valid_actions)) {
			$valid_actions = array(
			self::ACTION_UPLOAD,
			self::ACTION_ADD,
			self::ACTION_EDIT,
			self::ACTION_DELETE,
			self::ACTION_CLOSE,
			self::ACTION_OPEN,
			self::ACTION_TRASH,
			self::ACTION_UNTRASH,
			self::ACTION_SUBSCRIBE,
			self::ACTION_UNSUBSCRIBE,
			self::ACTION_COMMENT,
			self::ACTION_LINK,
			self::ACTION_UNLINK,
			self::ACTION_LOGIN,
			self::ACTION_LOGOUT,
			self::ACTION_ARCHIVE,
			self::ACTION_UNARCHIVE,
			self::ACTION_MOVE,
			self::ACTION_COPY,
			self::ACTION_READ,
			self::ACTION_DOWNLOAD,
			self::ACTION_CHECKOUT,
			self::ACTION_CHECKIN,
			self::ACTION_PRINT,
			self::ACTION_MARK_AS_SPAM,
			self::ACTION_UNMARK_AS_SPAM,
			self::ACTION_RELATION_ADDED,
			self::ACTION_RELATION_EDITED,
			self::ACTION_RELATION_REMOVED,
			self::ACTION_FORWARD, 
			self::ACTION_REPLY,
			self::ACTION_REPLY_ALL,
			); // array
		} // if
		
		Hook::fire('application_logs_valid_action', null, $valid_actions);

		return in_array($action, $valid_actions);
	} // isValidAction
	
	/**
	 * Return the condition that selects the logs of an object and of its comments
	 *
	 * The comment ids are resolved first and written as a literal id list: an `OR rel_object_id IN (SELECT ...)`
	 * makes MariaDB ignore the `object` index and scan the whole application_logs table.
	 *
	 * @param ApplicationDataObject $object
	 * @return string
	 */
	static function getObjectLogsTargetCondition($object) {
		$ids = array((int) $object->getId());
		$comment_ids = Comments::instance()->findAll(array('id' => true, 'conditions' => '`rel_object_id` = ' . (int) $object->getId()));
		if (is_array($comment_ids)) {
			foreach ($comment_ids as $comment_id) {
				$ids[] = (int) $comment_id;
			}
		}
		return '`rel_object_id` IN (' . implode(',', $ids) . ')';
	} // getObjectLogsTargetCondition

	/**
	 * Return the number of entries related to specific object, using the same conditions as getObjectLogs()
	 *
	 * @param ApplicationDataObject $object
	 * @param boolean $include_private
	 * @param boolean $include_silent
	 * @param string $extra_conditions
	 * @return integer
	 */
	static function countObjectLogs($object, $include_private = false, $include_silent = false, $extra_conditions="") {
		$private_filter = $include_private ? '1' : '0';
		$silent_filter = $include_silent ? '1' : '0';

		// users are counted like any other object, getObjectLogs() no longer lists the logs taken by the user
		return self::instance()->count('`is_private` <= '.$private_filter.' AND `is_silent` <= '.$silent_filter.' AND '.
			self::getObjectLogsTargetCondition($object) . $extra_conditions
		);
	}

	/**
	 * Return entries related to specific object
	 *
	 * If $include_private is set to true private entries will be included in result. If $include_silent is set to true
	 * logs marked as silent will also be included. $limit and $offset are there to control the range of the result,
	 * usually we don't want to pull the entire log but just the few most recent entries. If NULL they will be ignored
	 *
	 * @param ApplicationDataObject $object
	 * @param boolean $include_private
	 * @param boolean $include_silent
	 * @param integer $limit
	 * @param integer $offset
	 * @return array
	 */
	static function getObjectLogs($object, $include_private = false, $include_silent = false, $limit = null, $offset = null, $extra_conditions="") {
		$private_filter = $include_private ? 1 : 0;
		$silent_filter = $include_silent ? 1 : 0;		
		
		/* 
			COMMENTED SO WE CAN ANALYZE WHAT WAS INTENDED TO DO AND HOW TO FIX IT, 
			AND SHOW USER LOGS IN THE SAME WAY AS OTHER OBJECTS

		// User History

		if ($object instanceof Contact && $object->isUser()){		
			$private_filter = $include_private ? 1 : 0;
			$silent_filter = $include_silent ? 1 : 0;		
			$userCond = " AND `taken_by_id` = " . $object->getId();
			
			$conditions =  array(
				'`is_private` <= ? AND `is_silent` <= ? '.$userCond. $extra_conditions, 
				$private_filter, 
				$silent_filter); 
				
			return self::instance()->findAll(array(
				'conditions' => $conditions ,
				'order' => '`created_on` DESC',
				'limit' => $limit,
				'offset' => $offset,
			)); // findAll				
		} else {
			-------------------------------------------- */
	
			$logs = self::instance()->findAll(array(
				'conditions' => array('`is_private` <= ? AND `is_silent` <= ? AND '.
					self::getObjectLogsTargetCondition($object).$extra_conditions, $private_filter, $silent_filter),
				'order' => '`created_on` DESC',
				'limit' => $limit,
				'offset' => $offset,
			)); // findAll
		//}
		
		$next_offset = $offset + $limit;
		do {
			// Look for objects that user cannot see
			$removed = 0;
			foreach ($logs as $k => $log) {
				if ($log->getAction() == 'link') {
					$lobj = Objects::findObject($log->getLogData());
					if (!$lobj instanceof ApplicationDataObject || !can_access(logged_user(), $lobj->getMembers(), $lobj->getObjectTypeId(), ACCESS_LEVEL_READ)) {
						$removed++;
						unset($logs[$k]);
					}
				}
			}
			// Get more objects to substitute the removed ones
			if ($limit && $removed > 0) {
				$other_logs = self::instance()->findAll(array(
			        'conditions' => array('`is_private` <= ? AND `is_silent` <= ? AND `rel_object_id` = (?) AND `is_private` <= ? AND `is_silent` <= ? 
			        	AND (`rel_object_id`IN (SELECT `id` FROM '.Comments::instance()->getTableName(true).' WHERE `rel_object_id` = (?)) 
			        	AND `rel_object_id`IN (SELECT `object_id` FROM '.Timeslots::instance()->getTableName(true).' WHERE `rel_object_id` = (?)))'.$extra_conditions, $private_filter, $silent_filter, $object->getId(),$private_filter, $silent_filter, $object->getId(), $object->getId()),
			        'order' => '`created_on` DESC',
			        'limit' => $next_offset + $removed,
			        'offset' => $next_offset,
				)); // findAll
				$logs = array_merge($logs, $other_logs);
				$next_offset += $removed;
				if (count($logs) > $limit) $logs = array_slice($logs, 0, $limit);
			}
		} while ($removed > 0);
		
		return $logs;
	} // getObjectLogs

	static function getLastActivities($limit = 100) {
		$limit = (int) $limit;
		if ($limit <= 0 || $limit > 100) {
			$limit = 100;
		}
		$task_ot = ObjectTypes::findByName('task');
		$temp_task_ot = ObjectTypes::findByName('template_task');
		$timeslot_ot = ObjectTypes::findByName('timeslot');
		
		$members = active_context_members(false); // Context Members Ids
		$options = explode(",",user_config_option("filters_dashboard",null,null,true));
		
		$excluded_object_type_ids = array($temp_task_ot->getId());

		// report logs are kept for auditing only, they are not shown as activity
		foreach (array('report', 'report_category') as $audit_only_type_name) {
			$audit_only_ot = ObjectTypes::findByName($audit_only_type_name);
			if ($audit_only_ot instanceof ObjectType) {
				$excluded_object_type_ids[] = $audit_only_ot->getId();
			}
		}

		$extra_conditions = "AND action NOT IN ('login','logout','subscribe') AND al.created_by_id > '0'";
		if($options[1] == 0){//do not show timeslots
			$excluded_object_type_ids[] = $timeslot_ot->getId();
		}
		
		// task assignment conditions
		if (!SystemPermissions::userHasSystemPermission(logged_user(), 'can_see_assigned_to_other_tasks')) {
			$extra_conditions .= " AND IF((SELECT o.object_type_id FROM ".TABLE_PREFIX."objects o WHERE o.id=rel_object_id)=".$task_ot->getId().",
				(SELECT t.assigned_to_contact_id FROM ".TABLE_PREFIX."project_tasks t WHERE t.object_id=rel_object_id) = ".logged_user()->getId().",
				true)";
		}
		
		// exclude template tasks logs and timeslot logs if widget is configured to do so.
		if (count($excluded_object_type_ids) > 0) {
			//$extra_conditions .= " AND (SELECT o.object_type_id FROM ".TABLE_PREFIX."objects o WHERE o.id=rel_object_id) NOT IN (".implode(',', $excluded_object_type_ids).") ";
			//$extra_conditions .= " AND o.object_type_id NOT IN (".implode(',', $excluded_object_type_ids).") ";
		}
		
		// if logged user is guest dont show other users logs
		if (logged_user()->isGuest()) {
			$extra_conditions .= " AND al.`created_by_id`=".logged_user()->getId()." ";
		}
		
		Hook::fire("last_activities_list_extra_conditions", array(), $extra_conditions);
		
		//$joins_sql = "INNER JOIN ".TABLE_PREFIX."objects o ON o.id=al.rel_object_id";
		$joins_sql = "";
		$group_by_sql = "";
		$is_member_child = "";
		
		if(count($members) > 0){
			/*
			$joins_sql .= "
				LEFT JOIN ".TABLE_PREFIX."object_members om ON om.object_id=al.rel_object_id";
			
			$extra_conditions .= "AND om.member_id IN (" . implode ( ',', $members ) . ")";
			
			$group_by_sql = "
				GROUP BY al.id
				HAVING count(om.member_id) = ".count($members)."
			";
			*/
			foreach ($members as $mid) {
				
				$extra_conditions .= "
					and exists (
						select om.object_id from ".TABLE_PREFIX."object_members om force index (primary) 
						where om.object_id=al.rel_object_id and om.member_id=$mid
					)
				";
			}
			
			//do not display users logs
			$extra_conditions .= " AND NOT EXISTS(SELECT con.object_id FROM ".TABLE_PREFIX."contacts con WHERE con.object_id=rel_object_id AND user_type > 0)";
			
			// for members query
			$is_member_child = "AND mem.parent_member_id IN (" . implode ( ',', $members ) . ")";
		}
		
		//permissions
		$logged_user_pgs = implode(',', logged_user()->getPermissionGroupIds());
		$share_table_join = "";
		$permissions_condition = 'true';
		if(!logged_user()->isAdministrator()){
			// force to use the index by object_id to avoid performance issues.
			$share_table_join = " INNER JOIN ".TABLE_PREFIX."sharing_table sh USE INDEX (object_id) ON al.rel_object_id = sh.object_id";
			$permissions_condition = "sh.group_id  IN ($logged_user_pgs) ";
		}

		$sql = "SELECT al.id, (select o.object_type_id from ".TABLE_PREFIX."objects o where o.id=al.rel_object_id) as object_type_id
				FROM ".TABLE_PREFIX."application_logs al 
				$joins_sql
				$share_table_join
				WHERE 
					$permissions_condition 
					$extra_conditions
					$group_by_sql
				ORDER BY al.id DESC LIMIT $limit
		";
		$rows = DB::executeAll($sql);
		$id_rows = array();
		if( $rows) {
			foreach ($rows as $r) {
				if (!in_array($r['object_type_id'], $excluded_object_type_ids)) $id_rows[] = $r['id'];
			}
		}
		
		// if logged user is guest dont show other users logs
		$user_condition = "";
		if (logged_user()->isGuest()) {
			$user_condition .= " AND `created_by_id`=".logged_user()->getId();
		}
		
		$member_logs_sql = "SELECT al.id FROM ".TABLE_PREFIX."application_logs al
							INNER JOIN ".TABLE_PREFIX."members mem ON mem.id=al.member_id 
							INNER JOIN ".TABLE_PREFIX."contact_member_cache cmcache ON cmcache.member_id=mem.id AND cmcache.contact_id = ".logged_user()->getId()."
							WHERE al.member_id>0 and al.is_silent=0
							$user_condition
							$is_member_child
							ORDER BY al.id DESC LIMIT $limit";
		
		$m_id_rows = array_flat(DB::executeAll($member_logs_sql));
		
		$id_rows = array_filter(array_merge($id_rows, $m_id_rows));
		
		$logs = array();
		if (count($id_rows) > 0) {
			$logs = ApplicationLogs::instance()->findAll(array("condition" => "id IN (".implode(',',$id_rows).")", "order" => "created_on DESC"));
		}
		return $logs;
	}

} // ApplicationLogs

?>