<?php

/**
 * Timeslot class
 *
 * @author Carlos Palma <chonwil@gmail.com>
 */
class Timeslot extends BaseTimeslot {

	/**
	 * Timeslot # for specific object
	 *
	 * @var integer
	 */
	protected $timeslot_num = null;
	
	protected $assigned_user = null;
	
	protected $rel_object = null;
	
	protected $force_recalculate_billing = false;
	
	function setForceRecalculateBilling($force) {
		$this->force_recalculate_billing = $force;
	}
	function getForceRecalculateBilling() {
		return $this->force_recalculate_billing;
	}
	
	/**
	 * Return object connected with this action
	 *
	 * @access public
	 * @param void
	 * @return ContentDataObject
	 */
	function getRelObject() {
		if(is_null($this->rel_object)) {
			$this->rel_object = Objects::findObject($this->getRelObjectId());
		}
		return $this->rel_object;
	} // getObject

	
	/**
	 * Return timeslot #
	 *
	 * @param void
	 * @return integer
	 */
	function getTimeslotNum(Timeslot $timeslot) {
		if(is_null($this->timeslot_num)) {
			$object = $this->getRelObject();
			$this->timeslot_num = $object instanceof ContentDataObject ? $object->getTimeslotNum($this) : 0;
		} // if
		return $this->timeslot_num;
	} // getTimeslotNum

	/**
    * Return user assigned to this timeslot
    *
    * @access public
    * @param void
    * @return User
    */
    function getUser() {
      if(is_null($this->assigned_user)) {
        $this->assigned_user = Contacts::instance()->findById($this->getContactId());
      }
      return $this->assigned_user;
    }
    
    function isOpen() {
    	return $this->getEndTime() == null;
    }
	
    function getMinutes(){
    	if (!$this->getStartTime())
    		return 0;
    		
    	$endTime = $this->getEndTime();
    	if (!$endTime)
    		$endTime = $this->isPaused() ? $this->getPausedOn() : DateTimeValueLib::now();
    	$timeDiff = DateTimeValueLib::get_time_difference($this->getStartTime()->getTimestamp(),$endTime->getTimestamp(), $this->getSubtract());
    	
    	return $timeDiff['days'] * 1440 + $timeDiff['hours'] * 60 + $timeDiff['minutes'];
    }

    function getSeconds(){
    	if (!$this->getStartTime())
    		return 0;
    		
    	$endTime = $this->getEndTime();
    	if (!$endTime)
    		if ($this->getPausedOn())
    			$endTime = $this->getPausedOn();
    		else
    			$endTime = DateTimeValueLib::now();
    	$timeDiff = DateTimeValueLib::get_time_difference($this->getStartTime()->getTimestamp(),$endTime->getTimestamp(), $this->getSubtract());
    	
    	return $timeDiff['days'] * 86400 + $timeDiff['hours'] * 3600  + $timeDiff['minutes']* 60 + $timeDiff['seconds'];
    }

    function getSecondsSincePause(){
    	if (!$this->getPausedOn())
    		return 0;
    		
    	$endTime = DateTimeValueLib::now();
    	$timeDiff = DateTimeValueLib::get_time_difference($this->getPausedOn()->getTimestamp(),$endTime->getTimestamp());
    	
    	return $timeDiff['days'] * 86400 + $timeDiff['hours'] * 3600  + $timeDiff['minutes']* 60 + $timeDiff['seconds'];
    }
    
    function isPaused(){
    	return $this->getPausedOn() != null;
    }
    
    function pause(){
    	if ($this->isPaused())
    		throw new Error('Timeslot is already paused');
    	$dt = DateTimeValueLib::now();
		$this->setPausedOn($dt);
    }
    
    function resume(){
    	if (!$this->isPaused())
    		throw new Error('Timeslot is not paused');
    	$dt = DateTimeValueLib::now();
    	$timeToSubtract = $dt->getTimestamp() - $this->getPausedOn()->getTimestamp();
		$this->setPausedOn(null);
		$this->setSubtract($this->getSubtract() + $timeToSubtract);

		$allOpenTimeslot = Timeslots::getAllOpenTimeslotByObjectByUser(logged_user());
		// Handle open timeslots
		$t_controller = new TimeslotController();
		foreach ($allOpenTimeslot as $time){
			if($time->getId() != $this->getId()){
				$t_controller->handle_open_timeslot($time);
			}
		 }
    }
    
    function close($description = null){
     
    	if ($this->isPaused()) {
    		$this->setEndTime($this->getPausedOn());
    	} else {
    	  	$dt = DateTimeValueLib::now();
			$this->setEndTime($dt);
    	}
        	
    	//Billing
		$user = Contacts::instance()->findById(array_var($timeslot_data, 'contact_id', logged_user()->getId()));
		$billing_category_id = $user->getDefaultBillingId();
		$bc = BillingCategories::instance()->findById($billing_category_id);
		if ($bc instanceof BillingCategory) {
			$this->setBillingId($billing_category_id);
			$hourly_billing = $bc->getDefaultValue();
			$this->setHourlyBilling($hourly_billing);
			$this->setFixedBilling(number_format($hourly_billing * $hours, 2));
			$this->setIsFixedBilling(false);
		}
		
		if ($description)
			$this->setDescription($description);
    }


	/**
	 * After saving a time entry from any interface or api, inherit the task's members
	 */
	function classifyInTaskMembers() {
		if ($this->isInvoiced()) {
			return;
		}

		if ($this->getId() > 0) {
			$task = $this->getRelObject();

			if ($task instanceof ProjectTask) {
	
				$time_members = $this->getMembersMergedWithTaskMembers($this->getMembers(false));
	
				ObjectMembers::addObjectToMembers($this->getId(), $time_members);
				
			}
		}
	}


	/**
	 * The time entry inherits the task's members (see getMembersMergedWithTaskMembers),
	 * so addToRelatedMembers() must not replace them with the associated members of the time entry's project
	 *
	 * @return array
	 */
	function getMemberIdsInheritedFromRelatedObject() {
		// don't use getRelObject(), its cached object may be the previous task (e.g. when assigning a task to the time entry)
		$task = ProjectTasks::instance()->findById($this->getRelObjectId());
		if (!$task instanceof ProjectTask) {
			return array();
		}
		return $task->getMemberIds();
	}


	/**
	 * Analizes the time members and task members
	 * For each task member that belongs to a dimension that the time doesn't have any classification 
	 * it is merged with the time members.
	 * This is to inherit task's classification in dimensiosn where the user didn't or couldn't input a value
	 */
	function getMembersMergedWithTaskMembers($time_members = null) {

		if ($this->getId() > 0) {
			$task = $this->getRelObject();

			if ($task instanceof ProjectTask) {

				if (is_null($time_members)) {
					$time_members = $this->getMembers(false);
				}

				$task_members = $task->getMembers();
				$time_members_by_dimension = array();
	
				// build an array of members by dimension
				foreach ($time_members as $mem) {
					if ($mem instanceof Member) {
						if (!isset($time_members_by_dimension[$mem->getDimensionId()])) {
							$time_members_by_dimension[$mem->getDimensionId()] = array();
						}
						$time_members_by_dimension[$mem->getDimensionId()][] = $mem; 
					}
				}

				$persons_dim = Dimensions::findByCode('feng_persons');
				$persons_dim_id = $persons_dim instanceof Dimension ? $persons_dim->getId() : 0;
				
				$new_members = array();
				// for each task member whose dimension is not set in the time_members_by_dimension array add it to the new_members array
				foreach ($task_members as $task_member) {
					if ($task_member->getDimensionId() == $persons_dim_id) continue;

					if (!isset($time_members_by_dimension[$task_member->getDimensionId()])) {
						$new_members[] = $task_member;
					}
				}

				// merge time members with new members taken from task
				$time_members = array_merge($time_members, $new_members);
				
			}
		}

		return $time_members;
	}
    
    
	/**
	 * Return user who completed this timeslot
	 *
	 * @access public
	 * @param void
	 * @return User
	 */
	function getCompletedBy() {
		return $this->getUser();
	} // getCompletedBy
    
    // ---------------------------------------------------
	//  URLs
	// ---------------------------------------------------

	/**
	 * Return tag URL
	 *
	 * @param void
	 * @return string
	 */
	function getViewUrl() {
		$object = $this->getRelObject();
		return $object instanceof ContentDataObject ? $object->getObjectUrl() : '';
	} // getViewUrl

	/**
	 * Return add timeslot URL for specific object
	 *
	 * @param ContentDataObject $object
	 * @return string
	 */
	static function getOpenUrl(ContentDataObject $object) {
		return get_url('timeslot', 'open', array(
			'object_id' => $object->getId()
		));
	}
	
	static function getAddTimespanUrl(ContentDataObject $object) {
		return get_url('timeslot', 'add_timespan', array(
			'object_id' => $object->getId()
		));
	}
	
	/**
	 * Return close timeslot URL for specific object
	 *
	 * @param ContentDataObject $object
	 * @return string
	 */
	function getCloseUrl() {
		return get_url('timeslot', 'close', array(
			'id' => $this->getId()
		));
	}
	
	/**
	 * Return pause timeslot URL for specific object
	 *
	 * @param ContentDataObject $object
	 * @return string
	 */
	function getPauseUrl() {
		return get_url('timeslot', 'pause', array(
			'id' => $this->getId()
		));
	}
	
	/**
	 * Return resume timeslot URL for specific object
	 *
	 * @param ContentDataObject $object
	 * @return string
	 */
	function getResumeUrl() {
		return get_url('timeslot', 'resume', array(
			'id' => $this->getId()
		));
	}

	/**
	 * Return edit URL
	 *
	 * @param void
	 * @return string
	 */
	function getEditUrl($req_channel = '') {
		return get_url('time', 'edit_timeslot', array('id' => $this->getId(), 'req_channel' => $req_channel));
	}

	/**
	 * Return delete URL
	 *
	 * @param void
	 * @return string
	 */
	function getDeleteUrl($req_channel = '') {
		return get_url('time', 'delete_timeslot', array('id' => $this->getId(), 'req_channel' => $req_channel));
	}

	// ---------------------------------------------------
	//  Permissions
	// ---------------------------------------------------

	/**
	 * Can $user view this object
	 *
	 * @param User $user
	 * @return boolean
	 */
	function canView(Contact $user) {
		return can_read($user, $this->getMembers(), $this->getObjectTypeId());
		/*if ($this->getRelObject() instanceof ContentDataObject) {
			return can_read($user, $this->getRelObject()->getMembers(), $this->getRelObject()->getObjectTypeId());
		} else {
			return can_read($user, $this->getMembers(), $this->getObjectTypeId());
		}*/
	}

	/**
	 * Empty implementation of static method.
	 *
	 * Add tag permissions are done through ContentDataObject::canTimeslot() method. This
	 * will return timeslot permissions for specified object
	 *
	 * @param User $user
	 * @param array $context
	 * @return boolean
	 */
	static function canAdd(Contact $user, $context, &$notAllowedMember = '') {
		return can_add($user, $context, Timeslots::instance()->getObjectTypeId(), $notAllowedMember );
	}

	/**
	 * Empty implementation of static method. Update tag permissions are check by the taggable
	 * object, not tag itself
	 *
	 * @param Contact $user
	 * @return boolean
	 */
	/**
	 * Last reason canEdit() failed (set by Timeslot or plugins). Not stored in $_REQUEST.
	 *
	 * @var string|null
	 */
	private static $cant_edit_message = null;

	function isInvoiced() {
		return Plugins::instance()->isActivePlugin('income') &&
			$this->getColumnValue('invoicing_status') == 'invoiced';
	}

	static function setCantEditMessage($message) {
		self::$cant_edit_message = $message;
	}

	/**
	 * Message explaining why the last canEdit() returned false.
	 * Falls back to $default (or generic no-access lang) when unset.
	 *
	 * @param string|null $default
	 * @return string
	 */
	static function getCantEditMessage($default = null) {
		if (self::$cant_edit_message !== null && self::$cant_edit_message !== '') {
			return self::$cant_edit_message;
		}
		return $default !== null ? $default : lang('no access permissions');
	}

	function canEdit(Contact $user) {
		self::$cant_edit_message = null;

		if ($this->isInvoiced()) {
			self::$cant_edit_message = lang('you cannot edit invoiced time entry');
			return false;
		}

		$can_edit = can_write($user, $this->getMembers(), $this->getObjectTypeId());

		// additional validations that can be done by plugins to see if time can be edited
		Hook::fire('timeslot_can_edit', array('user'=>$user, 'timeslot'=>$this), $can_edit);

		return $can_edit;
		//return ($user->getId() == $this->getContactId() || can_manage_time($user));
	}

	/**
	 * Empty implementation of static method. Update tag permissions are check by the taggable
	 * object, not tag itself
	 *
	 * @param Contact $user
	 * @return boolean
	 */
	function canDelete(Contact $user) {
		// additional validations that can be done by plugins to see if time can be deleted
		if ($this->isInvoiced()) {
				// don't allow to delete if time entry is invoiced
				return false;
		}
		return can_delete($user, $this->getMembers(), $this->getObjectTypeId());
		//return ($user->getId() == $this->getContactId() || can_manage_time($user));
	}

	// ---------------------------------------------------
	//  System
	// ---------------------------------------------------

	/**
	 * Save the timeslot
	 * It requires a parameter, which is not compatible with ContentDataObject function save() (Which has no parameteres)
	 * Why modify the task when saving a timeslot? It should be modified in the calling function.
	 * 
	 * Commenting to see if we can replace all instances and simplify.
	 *
	 * @param $old_object_id It refers to the timeslot  
	 * @return boolean
	 */
	/**
	function save($old_object_id) {
		$is_new = $this->isNew();
		$saved = parent::save();
		if($saved) {
            if ($old_object_id){
                $old_task =  Objects::findObject($old_object_id);
                if($old_task instanceof ContentDataObject) {
                    $total_worked_time = $old_task->calculateTotalWorkedTime();
                    $old_task->saveTotalWorkedTime($total_worked_time,'total_worked_time');
                }
            }
		    
			$object = $this->getRelObject();
			if($object instanceof ContentDataObject) {
				if($is_new) {
					$object->onAddTimeslot($this);
				} else {
					$object->onEditTimeslot($this);
				}
			}
		}
		DB::execute("UPDATE ".TABLE_PREFIX."timeslots 
				SET worked_time=GREATEST(TIMESTAMPDIFF(MINUTE,start_time,end_time),0) - (subtract/60)
				WHERE object_id=".$this->getId());
		return $saved;
	}
	
	*/
	

	public $recalculate_task_values = true;

	/**
	 * Save the timeslot
	 *
	 * @return boolean
	 * @throws Exception if trying to add worked time to a parent task when it's not allowed
	 */
	static function isWorkedTimeBlockedForParent(ProjectTask $task) {
		$prevent = false;
		Hook::fire('get_prevent_adding_time_to_parent', array('time_type' => 'worked', 'is_parent' => $task->isParent()), $prevent);
		return $prevent;
	}

	/**
	 * Diagnostic log when an invoiced time entry is about to change.
	 * Lets us see who/what mutated billed amounts after invoicing.
	 */
	function logInvoicedMutation($reason, $extra = array()) {
		if (!$this->isInvoiced()) {
			return;
		}

		$user = function_exists('logged_user') ? logged_user() : null;
		$callers = array();
		foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $frame) {
			$fn = isset($frame['function']) ? $frame['function'] : '';
			if ($fn == 'logInvoicedMutation' || $fn == 'debug_backtrace') {
				continue;
			}
			$callers[] = (isset($frame['class']) ? $frame['class'].'::' : '') . $fn
				. (isset($frame['file']) ? ' ('.basename($frame['file']).':'.array_var($frame, 'line', '').')' : '');
		}

		$changed = array();
		foreach (array('hourly_billing', 'fixed_billing', 'is_fixed_billing', 'adv_billing_id', 'invoicing_status', 'contact_id', 'rel_object_id', 'start_time', 'end_time') as $col) {
			if ($this->isColumnModified($col)) {
				$changed[] = $col;
			}
		}
		if (!isset($extra['modified_columns'])) {
			$extra['modified_columns'] = $changed;
		}

		Logger::log(
			"[INVOICED_TIMESLOT_MUTATION] reason=$reason"
			." timeslot_id=".$this->getId()
			." task_id=".$this->getRelObjectId()
			." invoice_id=".$this->getColumnValue('invoice_id')
			." hourly_billing=".$this->getColumnValue('hourly_billing')
			." fixed_billing=".$this->getColumnValue('fixed_billing')
			." user_id=".($user instanceof Contact ? $user->getId() : 0)
			." user=".($user instanceof Contact ? $user->getObjectName() : '-')
			." c=".array_var($_REQUEST, 'c')." a=".array_var($_REQUEST, 'a')
			." extra=".json_encode($extra)
			." callers=".implode(' <- ', $callers),
			Logger::DEBUG,
			null,
			'INVOICED_TIMESLOT_MUTATION'
		);
	}

	/**
	 * Whether the "stop time entry" config option is enabled. Shared by every specific
	 * business-rule check below, since they're all gated by the same single option.
	 *
	 * @param ProjectTask $task
	 * @return boolean
	 */
	static function isTimeEntryLimitConfigEnabled(ProjectTask $task) {
		$prevent = false;
		Hook::fire('get_prevent_adding_time_over_estimated_hours', array('task' => $task), $prevent);
		return $prevent;
	}

	/**
	 * Whether the task is already at/over its estimated hours, or would go OVER them once
	 * $additional_minutes of new worked time is added — landing exactly ON the estimate is
	 * always allowed, since that entry is the one that legitimately completes the budget,
	 * not one added after it was already exhausted.
	 *
	 * $additional_minutes lets callers that already know the duration of the entry being
	 * saved (Timeslot::save()) catch a gross overrun on the very first entry ever added to
	 * the task, instead of only catching it on entries added AFTER the limit was already hit.
	 * Callers that only need to decide whether to allow opening a NEW, not-yet-timed action
	 * (starting a timer, showing the "add work" button) omit it: with $additional_minutes at
	 * its default of 0, "would go over" collapses to "already over", so this is equivalent to
	 * the plain pre-entry check those callers need.
	 *
	 * @param ProjectTask $task
	 * @param float $additional_minutes
	 * @return boolean
	 */
	static function isEstimatedHoursLimitReached(ProjectTask $task, $additional_minutes = 0) {
		$estimate = $task->getTimeEstimate();
		if ($estimate <= 0) {
			return false;
		}
		$worked_before = $task->getTotalWorkedTime();
		$already_at_limit = $worked_before >= $estimate;
		$would_go_over = ($worked_before + $additional_minutes) > $estimate;
		if (!$already_at_limit && !$would_go_over) {
			return false;
		}
		return self::isTimeEntryLimitConfigEnabled($task);
	}

	/**
	 * Whether the task is completed and, per the same config option, should no longer
	 * accept new worked time.
	 *
	 * @param ProjectTask $task
	 * @return boolean
	 */
	static function isTaskCompletedAndTimeEntryBlocked(ProjectTask $task) {
		if (!$task->isCompleted()) {
			return false;
		}
		return self::isTimeEntryLimitConfigEnabled($task);
	}

	/**
	 * Whether adding $additional_minutes of new worked time to $task should be blocked,
	 * for any of the business rules the "stop time entry" config option covers (estimated
	 * hours reached, or the task being completed).
	 *
	 * @param ProjectTask $task
	 * @param float $additional_minutes
	 * @return boolean
	 */
	static function isAddingMoreTimeBlocked(ProjectTask $task, $additional_minutes = 0) {
		return self::isEstimatedHoursLimitReached($task, $additional_minutes)
			|| self::isTaskCompletedAndTimeEntryBlocked($task);
	}

	/**
	 * The lang key explaining why Timeslot::isAddingMoreTimeBlocked() is true for $task,
	 * picking the most specific reason (completed takes precedence, since once a task is
	 * completed its estimated-hours standing stops being the relevant explanation).
	 *
	 * @param ProjectTask $task
	 * @param float $additional_minutes
	 * @return string
	 */
	static function getBlockedTimeEntryMessageKey(ProjectTask $task, $additional_minutes = 0) {
		if (self::isTaskCompletedAndTimeEntryBlocked($task)) {
			return 'cannot add time task completed';
		}
		return 'cannot add time task estimated hours reached';
	}

	/**
	 * Whether NEW time can be started/added to $object right now: base permissions first,
	 * and only then (for tasks) whether a business rule (estimated-hours limit, task
	 * completed) blocks it.
	 *
	 * Deliberately narrower than ContentDataObject::canAddTimeslot() — this is only for
	 * actions that add new time (opening a timer, quick-add, manual add, reassigning a
	 * timeslot to this task). Never use it to gate stopping/pausing/resuming/cancelling
	 * an already-running timer, or editing an entry without increasing its hours: those
	 * must keep working even once the task is blocked, or a running timer would become
	 * impossible to stop. Use $object->canAddTimeslot($user) (permissions only) there.
	 *
	 * @param ContentDataObject $object
	 * @param User $user
	 * @return boolean
	 */
	static function canStartNewTimeEntry($object, $user) {
		if (!($object instanceof ContentDataObject) || !$object->canAddTimeslot($user)) {
			return false;
		}
		if ($object instanceof ProjectTask && self::isAddingMoreTimeBlocked($object)) {
			return false;
		}
		return true;
	}

	/**
	 * Returns the lang key to show when Timeslot::canStartNewTimeEntry() is false, picking
	 * a more specific message than the generic permissions one when the reason is a known
	 * business rule rather than an actual permission issue. Permissions are checked first
	 * so a user who lacks access to a task that also happens to be blocked sees the
	 * permissions message, not the business-rule one.
	 *
	 * @param ContentDataObject $object
	 * @param User $user
	 * @return string
	 */
	static function getCannotStartTimeEntryMessage($object, $user) {
		if (!($object instanceof ContentDataObject) || !$object->canAddTimeslot($user)) {
			return 'no access permissions';
		}
		if ($object instanceof ProjectTask && self::isAddingMoreTimeBlocked($object)) {
			return self::getBlockedTimeEntryMessageKey($object);
		}
		return 'no access permissions';
	}

	/**
	 * Worked minutes this timeslot would have once saved, computed the same way the
	 * post-save UPDATE in save() derives `worked_time` (from start/end/subtract), so it
	 * can be compared against the currently persisted value before the row is written.
	 *
	 * @return float
	 */
	function calculateWorkedMinutesFromDates() {
		$start = $this->getStartTime();
		$end = $this->getEndTime();
		if (!($start instanceof DateTimeValue) || !($end instanceof DateTimeValue)) {
			return 0;
		}
		$diff_seconds = $end->getTimestamp() - $start->getTimestamp();
		if ($diff_seconds < 0) $diff_seconds = 0;
		return ($diff_seconds - (float) $this->getSubtract()) / 60;
	}

	/**
	 * Whether this save reassigns the timeslot to a different task/object than the one it
	 * was persisted against. When this is true, none of this row's old worked time can be
	 * credited against the new object's limit — from the new task's perspective, all of it
	 * is time that didn't exist there before.
	 *
	 * @return boolean
	 */
	function hasRelObjectIdChanged() {
		if ($this->isNew()) {
			return false;
		}
		$row = DB::executeOne("SELECT rel_object_id FROM ".TABLE_PREFIX."timeslots WHERE object_id=".$this->getId());
		if (!$row) {
			return false;
		}
		return (int) array_var($row, 'rel_object_id', 0) !== (int) $this->getRelObjectId();
	}

	/**
	 * Net minutes of worked time this save would add to the task it's (now) related to,
	 * compared to what's already attributed there. A new timeslot, or one reassigned from a
	 * different task, counts its full duration as new — the old task's prior credit for it
	 * doesn't carry over. Editing an entry in place without changing its task only counts
	 * the delta against its own previous value, so fixing a typo, adding a description, or
	 * shortening an entry is never seen as an increase, even if the task is at/over its limit.
	 *
	 * @return float
	 */
	function getWorkedTimeIncrease() {
		// Rounded to whole minutes to match the granularity `worked_time` is stored at,
		// so re-deriving an unchanged time range from the edit form never reads as a
		// spurious increase/decrease due to sub-minute float noise.
		$new_worked_time = round($this->calculateWorkedMinutesFromDates());
		if ($this->isNew() || $this->hasRelObjectIdChanged()) {
			return max($new_worked_time, 0);
		}
		$row = DB::executeOne("SELECT worked_time FROM ".TABLE_PREFIX."timeslots WHERE object_id=".$this->getId());
		$old_worked_time = $row ? (float) array_var($row, 'worked_time', 0) : 0;
		return max($new_worked_time - $old_worked_time, 0);
	}

	/**
	 * Whether this timeslot was still open (no end_time set yet, e.g. a running timer)
	 * before this save. Used so finalizing an already-running timer — stopping the clock —
	 * is never treated as "adding new time" for the estimated-hours check: the time already
	 * elapsed while it ran, and a user must always be able to stop a timer, even if the task
	 * has since hit its limit. Only a deliberately chosen new duration (a new entry, or
	 * increasing an already-closed entry) is subject to that check.
	 *
	 * @return boolean
	 */
	function wasOpenBeforeSave() {
		if ($this->isNew()) {
			return false;
		}
		$row = DB::executeOne("SELECT end_time FROM ".TABLE_PREFIX."timeslots WHERE object_id=".$this->getId());
		if (!$row) {
			return false;
		}
		$old_end_time = array_var($row, 'end_time');
		return empty($old_end_time) || $old_end_time == EMPTY_DATETIME;
	}

	function save() {

		$object = $this->getRelObject();
		if ($object instanceof ProjectTask) {
			if (self::isWorkedTimeBlockedForParent($object)) {
				throw new Exception(lang('cannot add worked time to parent tasks'));
			}
			if (!$this->wasOpenBeforeSave()) {
				$increase = $this->getWorkedTimeIncrease();
				if ($increase > 0 && self::isAddingMoreTimeBlocked($object, $increase)) {
					throw new Exception(lang(self::getBlockedTimeEntryMessageKey($object, $increase)));
				}
			}
		}

		$is_new = $this->isNew();
		if (!$is_new) {
			$this->logInvoicedMutation('timeslot.save');
		}

		Hook::fire('before_timeslot_save', $this, $null);

	    $saved = parent::save();
	    $skip_task_calculation = array_var($_SESSION, 'dont_calculate_anything', false);
	    if($saved && $this->recalculate_task_values && !$skip_task_calculation) {
	        if($object instanceof ContentDataObject) {
	            if($is_new) {
	                $object->onAddTimeslot($this);
	            } else {
	                $object->onEditTimeslot($this);
	            }
				$object->save();
	        }
	    }
		// calculate worked time using dates and paused time
	    DB::execute("UPDATE ".TABLE_PREFIX."timeslots
				SET worked_time=(GREATEST(TIMESTAMPDIFF(SECOND,start_time,end_time),0) - subtract)/60
				WHERE object_id=".$this->getId());

		// inherit task's classification
		// classify this time into the members of the related task of the dimensions where the time has no classification
		if (!$is_new) {
			$this->classifyInTaskMembers();
		}

	    return $saved;
	}

	/**
	 * Override general addToMembers function to classify this time entry in 
	 * the related task's members of the dimensions where the time doesn't have a value
	 */
	function addToMembers($members_array, $remove_old_comment_members = false, $is_multiple = false, $is_drag_and_drop = false) {

		if ($is_drag_and_drop) {
			// if classified by drag and drop we only receive the new member
			// to preven wrong reclassification we need to collect the members of the other dimensions before merging the associated task's members
			// we need to exclude previous classfication in the same dimension of the new member
			$new_member = $members_array[0];
			if (!$new_member) return;

			// iterate through the old members and exclude the one of the dimension of the new member
			$old_members = $this->getMembers();
			$diff_members = array();
			foreach ($old_members as $om) {
				if ($om->getDimensionId() != $new_member->getDimensionId()) {
					$diff_members[] = $om;
				}
			}
			// merge old classification with the new member 
			$members_array = array_merge($diff_members, $members_array);
		}
		
		// inherit task members for dimensions where $members_array doesn't have a value
		$members_array_merged = $this->getMembersMergedWithTaskMembers($members_array);

		// call the general addToMembers with the merged members
		return parent::addToMembers($members_array_merged, $remove_old_comment_members, $is_multiple);

	}

	/**
	 * Delete timeslot
	 *
	 * @param void
	 * @return null
	 */
	function delete() {
		$deleted = parent::delete();
		if($deleted) {
			$object = $this->getRelObject();
			if($object instanceof ContentDataObject) {
				$object->onDeleteTimeslot($this);
			}
		}
		return $deleted;
	}
	
	function trash($trashDate = NULL, $fire_hook = true) {
		parent::trash($trashDate, $fire_hook);

		$object = $this->getRelObject();
		if ($object instanceof ProjectTask){
			$object->calculatePercentComplete();
			Hook::fire('calculate_executed_cost_and_price', array(), $object);
		}
	}

	// ---------------------------------------------------
	//  ApplicationDataObject implementation
	// ---------------------------------------------------

	/**
	 * Return object name
	 *
	 * @param void
	 * @return string
	 */
	function getObjectName() {
		$object = $this->getRelObject();
		return $object instanceof ContentDataObject ? lang('timeslot on object', $object->getObjectName()) : lang($this->getObjectTypeName());
	}
	

	/**
	 * Return view tag URL
	 *
	 * @param void
	 * @return string
	 */
	function getObjectUrl() {
		return $this->getViewUrl();
	}

	function getArrayInfo($return_billing = true, $time_detail = false, $permissions_detail = false, $mem_path = true) {
		$task_name = '';
		
		$user = Contacts::instance()->findById($this->getContactId());
		if ($user instanceof Contact) {
			$displayname = $user->getObjectName();
		} else {
			$displayname = lang("n/a");
		}
		
		$general_info = $this->getObject()->getArrayInfo();
		
		$rel_object = $this->getRelObject();
		
		$result = array(
			'id' => $this->getId(),
			'date' => $this->getStartTime()->getTimestamp(),
			'time' => $this->getSeconds(),
			'mids' => $this->getMemberIds(),
			'uid' => $this->getContactId(),
			'uname' => $displayname,
			'lastupdated' => $general_info['dateUpdated'],
			'lastupdatedby' => $general_info['updatedBy'],
			'otid' => Timeslots::instance()->getObjectTypeId(),
			'description' => $this->getDescription(),
			'rel_object_id' => $this->getRelObjectId(),
			'rel_object_name' => $rel_object instanceof ContentDataObject ? $rel_object->getObjectName() : '',
			'worked_time' => $this->getColumnValue('worked_time'),
			'worked_hours' => round($this->getColumnValue('worked_time') / 60, 2),
		);
		
		if ($mem_path) {
			$result['memPath'] = json_encode($this->getMembersIdsToDisplayPath(true));
		}
		
		if ($time_detail) {
			$result['start_time'] = $this->getStartTime() instanceof DateTimeValue ? format_datetime($this->getStartTime()) : '';
			$result['start_time_ts'] = $this->getStartTime() instanceof DateTimeValue ? $this->getStartTime()->getTimestamp() : '';
			$result['end_time'] = $this->getEndTime() instanceof DateTimeValue ? format_datetime($this->getEndTime()) : '';
			if ($this->getEndTime() instanceof DateTimeValue) {
				$result['worked_time'] = DateTimeValue::FormatTimeDiff($this->getStartTime(), $this->getEndTime(), "hm", 60, $this->getSubtract());
			}
			$result['subtract'] = '';
			if ($this->getSubtract() > 0) {
				$now = DateTimeValueLib::now();
				$now_sub = DateTimeValueLib::now();
				$now_sub->add('s', $this->getSubtract());
				$result['subtract'] = DateTimeValue::FormatTimeDiff($now, $now_sub, "hm", 60, 0);
				$result['paused_time_sec'] = $this->getSubtract();
			}
			if ($this->getPausedOn() instanceof DateTimeValue) {
				$result['paused_on'] = format_datetime($this->getPausedOn());
				$result['paused_on_ts'] = $this->getPausedOn()->getTimestamp();
			}
		}
		if ($permissions_detail) {
			$result['can_edit'] = $this->canEdit(logged_user());
			$result['can_delete'] = $this->canDelete(logged_user());
		}
		if ($return_billing) {
			$result['cost_currency_id'] = $this->getCostCurrencyId();
			$result['rate_currency_id'] = $this->getRateCurrencyId();
			$result['is_fixed_cost'] = $this->getColumnValue('is_fixed_cost');
			$result['hourly_cost'] = $this->getColumnValue('hourly_cost');
			$result['total_cost'] = $this->getColumnValue('fixed_cost');
			$result['is_fixed_billing'] = $this->getColumnValue('is_fixed_billing');
			$result['hourlybilling'] = $this->getHourlyBilling();
			$result['totalbilling'] = $this->getFixedBilling();
			$result['uses_modified_keys'] = true;
			$result['fixed_billing'] = "";
			if ($this->getFixedBilling() > 0) {
				$c = Currencies::instance()->getCurrency($this->getRateCurrencyId());
				$c_symbol = $c instanceof Currency ? $c->getSymbol() : '';
				$result['rate_currency_sym'] = $c_symbol;
				$result['fixed_billing'] = format_money_amount($this->getFixedBilling(), $c_symbol);
			}
			$result['is_manual_cost'] = $this->getColumnValue('is_manual_cost');
			$result['is_manual_billing'] = $this->getColumnValue('is_manual_billing');
		}
		
		if ($this->getDescription() != '')
			$result['desc'] = $this->getDescription();
			
		if ($task_name != '')
			$result['tn'] = $task_name;
		
		Hook::fire('timeslot_info_additional_data', $this, $result);
		
		return $result;
	}


	function getChangedRelations($old_content_object) {
		$changed_relations = array();

		// task
		if ($this->getRelObjectId() != $old_content_object->getRelObjectId()) {

			// log the relation added with the new task
			if ($this->getRelObjectId() > 0) {
				$changed_relations['relation_added'][] = $this->getRelObjectId();
			}
			// log the removed relation with the old task
			if ($old_content_object->getRelObjectId() > 0) {
				$changed_relations['relation_removed'][] = $old_content_object->getRelObjectId();
			}

		} else if ($this->getRelObjectId() > 0) {
			// only log that the related object to the task has been edited
			$relation_key = 'relation_edited';

			// if the object has been trashed or untrashed then the relation is added or removed
			if ($this->isTrashed() && !$old_content_object->isTrashed()) { // sent to trash
				$relation_key = 'relation_removed';
			} else if (!$this->isTrashed() && $old_content_object->isTrashed()) { // restored from trash
				$relation_key = 'relation_added';
			}

			$changed_relations[$relation_key][] = $this->getRelObjectId();
		}

		return $changed_relations;
	}

	public static function getUsersFilteredByMembersAndPermissions($members = null) {

		$context = active_context();	
		$users = array();
		if (can_manage_time(logged_user())) {
			$users = Contacts::getAllUsers();
			// filter users by permissions only if any member is selected.
			if ($members && count($members) > 0) {
				$tmp_users = array();
				foreach ($users as $user) {
					if (can_add($user, $members, Timeslots::instance()->getObjectTypeId())) {
						$tmp_users[] = $user;
					}
				}
				$users = $tmp_users;
			}
		} else {
			if (can_add(logged_user(), $context, Timeslots::instance()->getObjectTypeId())) {
				$users = array(logged_user());
			}
		}

		return $users;
	}


	/**
	 * Changes the invoicing status of the timeslot.
	 * If the column 'invoicing_status' exists in the timeslots table, it changes the status of the timeslot and saves it.
	 * If the new status is 'pending', it also sets the invoice_id to 0.
	 * It creates an application log of the action.
	 *
	 * @param string $status The new invoicing status.
	 * @param int $invoice_id The id of the invoice associated with the timeslot.
	 * @return void
	 */
	function changeInvoicingStatus($status, $invoice_id = 0) {
		// to use when saving the application log
		$old_content_object = $this->generateOldContentObjectData();

		$old_status = $this->getColumnValue('invoicing_status');
		$invoice_id = $status == 'pending' ? 0 : $invoice_id;
		// update timeslot status
		$this->setColumnValue('invoice_id', $invoice_id);
		$this->setColumnValue('invoicing_status', $status);
		$this->setForceRecalculateBilling(true);
		
		// don't check workflow permissions here, because this action is not a direct action executed by the user, 
		// is triggered by other objects status change, like an invoice
		$this->override_workflow_permissions = true;
		
		// don't trigger the recalculation of associated task worked time, etc
		$this->recalculate_task_values = false;
	
		$this->save();
		
		$ret = null;
		Hook::fire("after_change_object_inv_status", array('object' => $this, 'old_status' => $old_status), $ret);

		ApplicationLogs::createLog($this, ApplicationLogs::ACTION_EDIT, false, true);
	}

	
} // Timeslot

?>