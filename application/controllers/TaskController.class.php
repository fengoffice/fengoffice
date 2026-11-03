<?php

/**
 * Controller for handling task list and task related requests
 *
 * @version 1.0
 * @author Ilija Studen <ilija.studen@gmail.com>
 */
class TaskController extends ApplicationController {

    /**
     * Construct the MilestoneController
     *
     * @access public
     * @param void
     * @return MilestoneController
     */
    function __construct() {
        parent::__construct();
        prepare_company_website_controller($this, 'website');
    }

    public $is_exporting = false;

    /**
     * True while serving the tasks list of the gantt view (for_gantt=1). The gantt loads every task
     * at once, so its rows only carry what the gantt draws and its groups skip the totals it leaves
     * blank; building full list rows for ~1,300 tasks exhausted the 128MB memory limit.
     */
    private $is_listing_for_gantt = false;

    private $_cached_order_by = null;
    private $_cached_order_dir = null;

// __construct

    private function task_item(ProjectTask $task) {
        return array(
            "id" => $task->getId(),
            "title" => clean($task->getObjectName()),
            "parent" => $task->getParentId(),
            "milestone" => $task->getMilestoneId(),
            "assignedTo" => $task->getAssignedTo() ? $task->getAssignedToName() : '',
            "completed" => $task->isCompleted(),
            "completedBy" => $task->getCompletedByName(),
            "isLate" => $task->isLate(),
            "daysLate" => $task->getLateInDays(),
            "priority" => $task->getPriority(),
            "percentCompleted" => $task->getPercentCompleted(),
            "duedate" => ($task->getDueDate() ? $task->getDueDate()->getTimestamp() : '0'),
            "order" => $task->getOrder()
        );
    }

    function quick_add_task() {
        if (logged_user()->isGuest()) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }

        $notAllowedMember = '';
        if (!ProjectTask::canAdd(logged_user(), active_context(), $notAllowedMember)) {
            flash_error(get_can_add_error_message($notAllowedMember, lang('tasks')));
            ajx_current("empty");
            return;
        }

        ajx_current("empty");
        $task = new ProjectTask();
        $task_data = array_var($_POST, 'task');
        $parent_id = array_var($task_data, 'parent_id', 0);
        $parent = ProjectTasks::instance()->findById($parent_id);

        if (is_array($task_data)) {
            $task_data['due_date'] = getDateValue(array_var($task_data, 'task_due_date'));
            $task_data['start_date'] = getDateValue(array_var($task_data, 'task_start_date'));

            if ($task_data['due_date'] instanceof DateTimeValue) {
                $duetime = getTimeValue(array_var($task_data, 'task_due_time'));
                if (is_array($duetime)) {
                    $task_data['due_date']->setHour(array_var($duetime, 'hours'));
                    $task_data['due_date']->setMinute(array_var($duetime, 'mins'));
                    $task_data['due_date']->advance(logged_user()->getUserTimezoneValue() * -1);
                }
                $task_data['use_due_time'] = is_array($duetime);
            }
            if ($task_data['start_date'] instanceof DateTimeValue) {
                $starttime = getTimeValue(array_var($task_data, 'task_start_time'));
                if (is_array($starttime)) {
                    $task_data['start_date']->setHour(array_var($starttime, 'hours'));
                    $task_data['start_date']->setMinute(array_var($starttime, 'mins'));
                    $task_data['start_date']->advance(logged_user()->getUserTimezoneValue() * -1);
                }
                $task_data['use_start_time'] = is_array($starttime);
            }

            if (config_option("wysiwyg_tasks")) {
                $task_data['type_content'] = "html";
                $task_data['text'] = process_wysiwyg_html_content(array_var($task_data, 'text'));
            } else {
                $task_data['type_content'] = "text";
            }

            $task_data['object_type_id'] = $task->getObjectTypeId();

            $task->setFromAttributes($task_data);

            if (array_var($task_data, 'is_completed', false) == 'true') {
                $task->setCompletedOn(DateTimeValueLib::now());
                $task->setCompletedById(logged_user()->getId());
            }

            try {
                DB::beginWork();
                $task->save();
                $totalMinutes = (array_var($task_data, 'hours') * 60) + (array_var($task_data, 'minutes'));
                $task->setTimeEstimate($totalMinutes);
                $task->save();

                $gb_member_ids = array_var($task_data, 'members');
                $member_ids = array();
                $persons_dim = Dimensions::findByCode('feng_persons');
                $persons_dim_id = $persons_dim instanceof Dimension ? $persons_dim->getId() : 0;
                if ($parent) {
                    if (count($parent->getMembers()) > 0) {
                        foreach ($parent->getMembers() as $member) {
                            if ($member->getDimensionId() != $persons_dim_id) {
                                $member_ids[] = $member->getId();
                            }
                        }
                    }
                    $task->setMilestoneId($parent->getMilestoneId());
                    $task->save();
                }

                if (count($member_ids) == 0) {
                    $member_ids = active_context_members(false);
                }

                // get member ids
                if ($gb_member_ids && !empty($gb_member_ids)) {
                    $member_ids = json_decode(array_var($task_data, 'members'));
                }

                $object_controller = new ObjectController();
                $object_controller->add_to_members($task, $member_ids);

                apply_default_task_subscribers_on_create($task);

                $assignee = $task->getAssignedToContact();
                $assignee_to_me = false;
                if ($assignee instanceof Contact && $assignee->getId() == logged_user()->getId()) {
                    $assignee_to_me = true;
                }

                // create default reminder by user config option
                if ($task->getDueDate() != null && user_config_option("add_task_default_reminder")) {
                    $reminder = new ObjectReminder();
                    $def = explode(",", user_config_option("reminders_tasks"));
                    $minutes = $def[2] * $def[1];
                    $reminder->setMinutesBefore($minutes);
                    $reminder->setType($def[0]);
                    $reminder->setContext("due_date");
                    $reminder->setObject($task);
                    $reminder->setUserId(0);
                    $date = $task->getDueDate();

                    if ($date instanceof DateTimeValue) {
                        $rdate = new DateTimeValue($date->getTimestamp() - $minutes * 60);
                        $reminder->setDate($rdate);
                    }
                    $reminder->save();
                }

                $subs = array();
                if (config_option('multi_assignment') && Plugins::instance()->isActivePlugin('crpm')) {
                    $json_subtasks = json_decode(array_var($_POST, 'multi_assignment'), true);
                    $subtasks = array();
                    $line = 0;
                    if (is_array($json_subtasks)) {
                        foreach ($json_subtasks as $json_subtask) {
                            $subtasks[$line]['assigned_to_contact_id'] = $json_subtask['assigned_to_contact_id'];
                            $subtasks[$line]['name'] = $json_subtask['name'];
                            $subtasks[$line]['time_estimate_hours'] = $json_subtask['time_estimate_hours'];
                            $subtasks[$line]['time_estimate_minutes'] = $json_subtask['time_estimate_minutes'];
                            $line++;
                        }
                    }
                    Hook::fire('save_subtasks', array('task' => $task, 'is_new' => true), $subtasks);

                    $subtasks = ProjectTasks::instance()->findAll(array(
                                'conditions' => '`parent_id` = ' . DB::escape($task->getId())
                    )); // findAll
                    foreach ($subtasks as $sub) {
                        $subs[] = $sub->getArrayInfo();
                    }
                }

                //for calculate member status we save de task again after the object have the members
                $task->save();

                DB::commit();
                $isSailent = true;
                // notify asignee
                if ((array_var($task_data, 'notify') == 'true' || (user_config_option("can notify from quick add") && !user_config_option("show_notify_checkbox_in_quick_add"))) && !$assignee_to_me) {
                    $isSailent = false;
                    try {
                        Notifier::taskAssigned($task);
                    } catch (Exception $e) {
                        Logger::log($e->getMessage());
                        Logger::log($e->getTraceAsString());
                    } // try
                }
                ApplicationLogs::createLog($task, ApplicationLogs::ACTION_ADD, null, $isSailent);
                ajx_extra_data(array("task" => $task->getArrayInfo(), 'subtasks' => $subs));
                flash_success(lang('success add task', $task->getObjectName()));
            } catch (Exception $e) {
                DB::rollback();
                flash_error($e->getMessage());
            } // try
        } // if
    }

    function quick_edit_multiple_task() {
        if (logged_user()->isGuest()) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }
        ajx_current("empty");

        $tasks_info = array();
        $task_names = array();

        $tasks_data = array_var($_POST, 'tasks');

        foreach ($tasks_data as $task_data) {
            $task_id = array_var($task_data, 'id');

            $task = ProjectTasks::instance()->findById($task_id);
            if (!($task instanceof ProjectTask)) {
                continue;
            }

            if (!$task->canEdit(logged_user())) {
                continue;
            }

            $subs = $this->do_quick_edit_task($task_data, $task);
            if (!is_array($subs)) $subs = array();

            $p = $task->getParent();
            $parent = $p instanceof ProjectTask ? $p->getArrayInfo() : '';

            $tasks_info[] = array("task" => $task->getArrayInfo(), 'subtasks' => $subs, 'parent' => $parent);
            $task_names[] = $task->getObjectName();
        }
        if (count($tasks_info) > 0) {
            ajx_extra_data(array("tasks" => $tasks_info));
            flash_success(lang('success edit task list', implode(', ', $task_names)));
        }
    }

    function quick_edit_task() {
        if (logged_user()->isGuest()) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }
        ajx_current("empty");

        $task = ProjectTasks::instance()->findById(get_id());
        if (!($task instanceof ProjectTask)) {
            flash_error(lang('task list dnx'));
            return;
        }

        if (!$task->canEdit(logged_user())) {
            flash_error(lang('no access permissions'));
            return;
        }

        $task_data = array_var($_POST, 'task');
        $type_related = array_var($_POST, 'type_related');

        $subs = $this->do_quick_edit_task($task_data, $task, $type_related);
        if (!is_array($subs)) $subs = array();
        $p = $task->getParent();
        $parent = $p instanceof ProjectTask ? $p->getArrayInfo() : '';
        ajx_extra_data(array("task" => $task->getArrayInfo(), 'subtasks' => $subs, 'parent' => $parent));
        flash_success(lang('success edit task', $task->getObjectName()));
    }

    /**
     * Updates the percent completed of all subtasks when a parent task 
     * has manually set percent completed
     *
     * @param array $task_data The parent task with manually set percent completed
     * @return void
     */
    private function updateSubtasksPercentCompleted($task, $task_data) {
        if(!config_option('match_subtask_percent_completed')) {
            return;
        }

        if (!$task instanceof ProjectTask) {
            return;
        }

        // Check if the task is new or if the percent completed has not changed
        if(!$task->isNew() && $task->getPercentCompleted() == array_var($task_data, 'percent_completed')) {
            return;
        }

        // Check if the task has manually set percent completed
        if (!array_var($task_data, 'is_manual_percent_completed', false)) {
            return;     
        }

        $subtasks = $task->getAllSubTasks(false);

        if (count($subtasks) == 0) {
            return;
        }

        $percent_completed = array_var($task_data, 'percent_completed', 0);

        $hook_check['eligible'] = true;
        $hook_check['message'] = '';
        Hook::fire('update_subtasks_percent_completed_using_parent', array('subtasks' => $subtasks, 'percent_completed' => $percent_completed), $hook_check);

        if($hook_check['eligible'] != true) {
            flash_error($hook_check['message']);
            ajx_current("empty");
            return true;
        }

        // reverse the order of subtasks
        $subtasks = array_reverse($subtasks);

        
        if (count($subtasks) > 0) {
            DB::beginWork();
            try {
                foreach ($subtasks as $subtask) {
                    if ($subtask instanceof ProjectTask) {
                        // skip completed subtasks
                        if ($subtask->isCompleted()) {
                            continue;
                        }
                        $subtask->setIsManualPercentCompleted(true);
                        $subtask->setPercentCompleted($percent_completed);
                        Hook::fire('calculate_estimated_and_executed_financials', array('calculate_parents' => false), $subtask);
                        $subtask->save();  
                    }
                }
                DB::commit();
            } catch (Exception $e) {
                DB::rollback();
                Logger::log("Error updating subtasks percent completed: " . $e->getMessage());
            }
        }

    }

    private function recalculateInlineCustomPropertyFormulas($task, $modified_cp_ids) {
        $recalculated_values = array();
        $modified_cp_ids = array_values(array_unique(array_map('intval', $modified_cp_ids)));
        if (count($modified_cp_ids) == 0) {
            return $recalculated_values;
        }

        if (!Plugins::instance()->isActivePlugin('advanced_core')) {
            return $recalculated_values;
        }

        Env::useHelper('advanced_custom_properties', 'advanced_core');
        if (!function_exists('apply_formula_to_calculated_custom_property')) {
            return $recalculated_values;
        }

        $calculated_cps = CustomProperties::instance()->findAll(array(
            'conditions' => array(
                '`object_type_id` = ? AND `formula` != "" AND `is_calculated` = 1',
                ProjectTasks::instance()->getObjectTypeId()
            )
        ));
        if (!is_array($calculated_cps) || count($calculated_cps) == 0) {
            return $recalculated_values;
        }

        $depends_by_cp = array();
        foreach ($calculated_cps as $calculated_cp) {
            preg_match_all('/\[cp_(\d+)\]/', $calculated_cp->getFormula(), $matches);
            $depends_by_cp[(int)$calculated_cp->getId()] = array_map('intval', array_var($matches, 1, array()));
        }

        $queue = $modified_cp_ids;
        $processed_edges = array();
        while (count($queue) > 0) {
            $changed_cp_id = array_shift($queue);

            foreach ($calculated_cps as $calculated_cp) {
                $calculated_cp_id = (int)$calculated_cp->getId();
                if ($calculated_cp_id == $changed_cp_id) {
                    continue;
                }
                if (!in_array($changed_cp_id, array_var($depends_by_cp, $calculated_cp_id, array()))) {
                    continue;
                }

                $edge_key = $changed_cp_id . ':' . $calculated_cp_id;
                if (isset($processed_edges[$edge_key])) {
                    continue;
                }
                $processed_edges[$edge_key] = true;

                $value = apply_formula_to_calculated_custom_property($task, $calculated_cp);
                if (is_null($value)) {
                    continue;
                }

                Hook::fire('before_save_custom_property_value', array('object' => $task, 'custom_prop' => $calculated_cp), $value);
                $saved_value = inline_cp_save_value($task, $calculated_cp, $value);
                inline_cp_update_search_index($task, $calculated_cp, $saved_value);

                $recalculated_values[$calculated_cp_id] = $saved_value;
                $queue[] = $calculated_cp_id;
            }
        }

        return $recalculated_values;
    }

    private function saveInlineCustomPropertyValues($task, $cp_values_to_save) {
        Env::useHelper('inline_cp_edit');

        $task_ot_id      = (int) ProjectTasks::instance()->getObjectTypeId();
        $saved_values    = array();
        $modified_cp_ids = array();

        foreach ($cp_values_to_save as $cp_id => $cp_val) {
            $cp_id = (int)$cp_id;
            if ($cp_id <= 0) {
                continue;
            }

            $custom_property = CustomProperties::instance()->findById($cp_id);
            $error_message = null;
            if (!inline_cp_can_edit($custom_property, $task_ot_id, $task, $error_message)) {
                throw new Exception($error_message);
            }

            $value = inline_cp_normalize_value($custom_property, $cp_val, $task->getId());
            Hook::fire('before_save_custom_property_value', array('object' => $task, 'custom_prop' => $custom_property), $value);

            $saved_value = inline_cp_save_value($task, $custom_property, $value);
            inline_cp_update_search_index($task, $custom_property, $value);

            $saved_values[$cp_id] = $value;
            $modified_cp_ids[] = $cp_id;
        }

        $recalculated_values = $this->recalculateInlineCustomPropertyFormulas($task, $modified_cp_ids);
        foreach ($recalculated_values as $cp_id => $value) {
            $saved_values[$cp_id] = $value;
        }

        if (count($saved_values) > 0) {
            Hook::fire('after_save_custom_properties', array(
                'obj_custom_properties' => $saved_values,
            ), $task);
        }
    }

    private function do_quick_edit_task($task_data, &$task, $type_related = null) {

        // set task dates
        if (is_array($task_data)) {
            foreach ($task_data as $k => &$v) {
                $v = remove_scripts($v);
            }
            $send_edit = false;
            if ($task->getAssignedToContactId() == array_var($task_data, 'assigned_to_contact_id')) {
                $send_edit = true;
            }

            // Only process date fields if they were actually sent in the POST.
            // Time field present (regular form): honor it. Time field absent
            // (inline editor): preserve the task's existing hour/minute and
            // use_*_time flag. No advance(-tz) on the preserve branch — the
            // existing h/m are already in stored UTC form.
            if (array_key_exists('task_due_date', $task_data)) {
                $task_data['due_date'] = getDateValue(array_var($task_data, 'task_due_date'));
                if ($task_data['due_date'] instanceof DateTimeValue) {
                    if (array_key_exists('task_due_time', $task_data)) {
                        $duetime = getTimeValue(array_var($task_data, 'task_due_time'));
                        if (is_array($duetime)) {
                            $task_data['due_date']->setHour(array_var($duetime, 'hours'));
                            $task_data['due_date']->setMinute(array_var($duetime, 'mins'));
                            $task_data['due_date']->advance(logged_user()->getUserTimezoneValue() * -1);
                        }
                        $task_data['use_due_time'] = is_array($duetime);
                    } else if ($task->getUseDueTime() && $task->getDueDate() instanceof DateTimeValue) {
                        $task_data['due_date']->setHour($task->getDueDate()->getHour());
                        $task_data['due_date']->setMinute($task->getDueDate()->getMinute());
                        $task_data['use_due_time'] = 1;
                    }
                }
            }
            if (array_key_exists('task_start_date', $task_data)) {
                $task_data['start_date'] = getDateValue(array_var($task_data, 'task_start_date'));
                if ($task_data['start_date'] instanceof DateTimeValue) {
                    if (array_key_exists('task_start_time', $task_data)) {
                        $starttime = getTimeValue(array_var($task_data, 'task_start_time'));
                        if (is_array($starttime)) {
                            $task_data['start_date']->setHour(array_var($starttime, 'hours'));
                            $task_data['start_date']->setMinute(array_var($starttime, 'mins'));
                            $task_data['start_date']->advance(logged_user()->getUserTimezoneValue() * -1);
                        }
                        $task_data['use_start_time'] = is_array($starttime);
                    } else if ($task->getUseStartTime() && $task->getStartDate() instanceof DateTimeValue) {
                        $task_data['start_date']->setHour($task->getStartDate()->getHour());
                        $task_data['start_date']->setMinute($task->getStartDate()->getMinute());
                        $task_data['use_start_time'] = 1;
                    }
                }
            }

            // Block start > due. Fall back to the task's current value for whichever
            // side wasn't posted (inline edits send only one date). flash_error, not
            // ajx_extra_data: the caller's flash_success would otherwise clobber our
            // errorCode at response finalization (Env::executeAction).
            $effective_start = array_key_exists('start_date', $task_data) ? $task_data['start_date'] : $task->getStartDate();
            $effective_due   = array_key_exists('due_date',   $task_data) ? $task_data['due_date']   : $task->getDueDate();
            if ($effective_start instanceof DateTimeValue && $effective_due instanceof DateTimeValue
                && $effective_start->getTimestamp() > $effective_due->getTimestamp()) {
                ajx_current("empty");
                flash_error(lang('start date cannot be greater than due date'));
                return;
            }

            //control date subtask with parent
            if (array_var($task_data, 'control_dates') == "child") {
                $parent = $task->getParent();
                if ($parent->getStartDate() instanceof DateTimeValue && $task_data['start_date'] instanceof DateTimeValue) {
                    if ($task_data['start_date']->getTimestamp() < $parent->getStartDate()->getTimestamp()) {
                        $parent->setStartDate($task_data['start_date']);
                        $parent->setUseStartTime($task_data['use_start_time']);
                    }
                } else {
                    $parent->setStartDate($task_data['start_date']);
                    $parent->setUseStartTime(array_var($task_data, 'use_start_time', 0));
                }
                if ($parent->getDueDate() instanceof DateTimeValue && $task_data['due_date'] instanceof DateTimeValue) {
                    if ($task_data['due_date']->getTimestamp() > $parent->getDueDate()->getTimestamp()) {
                        $parent->setDueDate($task_data['due_date']);
                        $parent->setUseDueTime($task_data['use_due_time']);
                    }
                } else {
                    $parent->setDueDate($task_data['due_date']);
                    $parent->setUseDueTime(array_var($task_data, 'use_due_time', 0));
                }
                // calculate and set estimated time
                if (array_var($task_data, 'hours') !== null || array_var($task_data, 'minutes') !== null) {
                    $totalMinutes = (array_var($task_data, 'hours') * 60) + (array_var($task_data, 'minutes'));
                    $parent->setTimeEstimate($totalMinutes);
                }
                $parent->save();
            }

            if (config_option("wysiwyg_tasks")) {
                $task_data['type_content'] = "html";
                if (array_var($task_data, 'text') !== null) {
                    $task_data['text'] = process_wysiwyg_html_content(array_var($task_data, 'text'));
                }
            } else {
                $task_data['type_content'] = "text";
            }

            // Validate Custom Property values BEFORE any writes so a bad inline
            // edit (missing required, non-numeric amount) never partially persists.
            // Client also validates but the server is the source of truth.
            $cp_values_to_validate = array_var($task_data, 'custom_property_values');
            if (is_array($cp_values_to_validate) && count($cp_values_to_validate) > 0) {
                Env::useHelper('inline_cp_edit');
                $task_ot_id = (int) ProjectTasks::instance()->getObjectTypeId();
                foreach ($cp_values_to_validate as $cp_id_v => $cp_val_v) {
                    $cp_id_v = (int)$cp_id_v;
                    if ($cp_id_v <= 0) continue;
                    $cp_def = CustomProperties::instance()->findById($cp_id_v);
                    $cp_error_message = null;
                    if (!inline_cp_can_edit($cp_def, $task_ot_id, $task, $cp_error_message)) {
                        ajx_current("empty");
                        ajx_extra_data(array(
                            'errorCode'    => 1,
                            'errorMessage' => $cp_error_message,
                        ));
                        return;
                    }

                    // Required check.
                    if ($cp_def->getIsRequired()) {
                        $is_empty = ($cp_val_v === null)
                                 || (is_string($cp_val_v) && trim($cp_val_v) === '')
                                 || (is_array($cp_val_v) && count($cp_val_v) === 0);
                        if ($is_empty) {
                            ajx_current("empty");
                            ajx_extra_data(array(
                                'errorCode'    => 1,
                                'errorMessage' => lang('value cannot be empty', clean($cp_def->getName())),
                            ));
                            return;
                        }
                    }

                    // Numeric / amount type check — only when a value was provided.
                    $cp_type_v = $cp_def->getType();
                    $cp_value_to_check = is_array($cp_val_v) ? array_var($cp_val_v, 'amount') : $cp_val_v;
                    if (($cp_type_v === 'numeric' || $cp_type_v === 'amount')
                        && is_string($cp_value_to_check) && trim($cp_value_to_check) !== ''
                        && !is_numeric(str_replace(',', '', $cp_value_to_check))) {
                        ajx_current("empty");
                        ajx_extra_data(array(
                            'errorCode'    => 1,
                            'errorMessage' => lang('value must be numeric', clean($cp_def->getName())),
                        ));
                        return;
                    }
                }
            }

            // Generate old content object data BEFORE modifying the task
            // This is needed for ApplicationLogs to properly track old and new values
            $task->generateOldContentObjectData();

            $task->setFromAttributes($task_data);

            if (array_var($_GET, 'dont_mark_as_read')) {
                $is_read = $task->getIsRead(logged_user()->getId());
            }

            try {
                DB::beginWork();

                if (config_option('multi_assignment') && Plugins::instance()->isActivePlugin('crpm')) {
                    if (array_var($task_data, 'multi_assignment_aplly_change') == 'subtask') {
                        $null = null;
                        Hook::fire('edit_subtasks', $task, $null);
                    }
                }

                // calculate and set estimated time
                if (array_var($task_data, 'hours') !== null || array_var($task_data, 'minutes') !== null) {
                    $totalMinutes = (array_var($task_data, 'hours') * 60) + (array_var($task_data, 'minutes'));
                    $task->setTimeEstimate($totalMinutes);
                }
                $task->save();

                $task->calculatePercentComplete();

                // get member ids — only process if member-related data was explicitly sent.
                // Without this guard, inline edits (which send only a single field like title)
                // would pass an empty $member_ids to add_to_members() and WIPE all dimensions.
                $has_member_data = array_var($task_data, 'members')
                    || isset($task_data['keep_members'])
                    || isset($task_data['remove_from_dimension'])
                    || array_var($task_data, 'member_id');

                // subtasks modified along with the task, so the caller can send them back to the list
                $subtasks_changed = false;

                if ($has_member_data) {
                    $contact_ot_id = ObjectTypes::findByName('person')->getId();
                    $previous_member_ids = $task->getMemberIds(array($contact_ot_id));

                    $member_ids = array();
                    if (array_var($task_data, 'members')) {
                        $member_ids = json_decode(array_var($task_data, 'members'));
                    }

                    if (isset($task_data['keep_members']) && $task_data['keep_members']) {
                        $member_ids = $task->getMemberIds();
                    }

                    $remove_members_from_dim = array_var($task_data, 'remove_from_dimension');
                    if (isset($task_data['remove_from_dimension'])) {
                        $old_members = $task->getMembers();
                        foreach ($old_members as $old_mem) {
                            if ($old_mem->getDimensionId() != $remove_members_from_dim)
                                $member_ids[] = $old_mem->getId();
                        }
                    }

                    // get member id when changing member via drag & drop
                    if (array_var($task_data, 'member_id')) {
                        $member_ids[] = array_var($task_data, 'member_id');
                    }

                    $subtasks = $task->getAllSubTasks();

                    // add to members, subscribers, etc
                    $object_controller = new ObjectController();
                    if (count($member_ids) > 0 || !isset($task_data['remove_from_dimension'])) {
                        $object_controller->add_to_members($task, $member_ids);

                        // apply the classification changes to the subtasks the same way edit_task does:
                        // only the dimensions this save changed, following the mode configured for each one
                        // in 'apply_classification_to_subtasks' (never / if_empty / always)
                        $changed_dimension_ids = changed_classification_dimension_ids($previous_member_ids, $member_ids);
                        if (count($subtasks) > 0 && count($changed_dimension_ids) > 0) {
                            $subtask_member_ids = $member_ids;
                            Hook::fire('modify_subtasks_member_ids', array('task' => $task, 'parent' => $task->getParent()), $subtask_member_ids);
                            $members_for_subtasks = count($subtask_member_ids) > 0
                                ? Members::instance()->findAll(array('conditions' => "id IN (" . implode(',', $subtask_member_ids) . ")"))
                                : array();

                            $task->apply_members_to_subtasks($members_for_subtasks, true, $changed_dimension_ids);

                            $applied_dimension_ids = array_diff($changed_dimension_ids, dimensions_not_applied_to_subtasks($changed_dimension_ids));
                            if (count($applied_dimension_ids) > 0) $subtasks_changed = true;
                        }

                        // apply the classification changes to related time entries and expenses
                        if (count($changed_dimension_ids) > 0) {
                            $task->override_related_objects_classification();
                        }

                        // Clear both ObjectMembers caches so getArrayInfo() returns fresh
                        // member data (including the correct memPath for dimension cells).
                        $tasks_to_update = $subtasks;
                        $tasks_to_update[] = $task;
                        foreach ($tasks_to_update as $task_to_update) {
                            ObjectMembers::instance()->clearCachedObjectMembers($task_to_update->getId());
                            ObjectMembers::clearMembersExtraCacheForObject($task_to_update->getId());
                        }
                    }
                }

                apply_default_task_subscribers_on_edit($task);

                $task->resetIsRead();

                $log_info = '';
                if ($send_edit == true) {
                    $log_info = $task->getAssignedToContactId();
                } else if ($send_edit == false) {
                    $task->setAssignedBy(logged_user());
                    $task->save();
                }


                //edit reminders accordingly
                if ($task->getDueDate() != null && !$task->isCompleted() && $task->getSubscriberIds() != null) { //to make sure the task has a due date and it is not completed yet, and that it has subscribed people						
                    $old_reminders = ObjectReminders::getByObject($task);
                    if ($old_reminders != null) {
                        $object_controller = new ObjectController();
                        $object_controller->update_reminders($task, $old_reminders); //updating the old ones						
                    } else if ($task->getAssignedTo() == null //if there is no asignee, but it still has subscribers
                            || (user_config_option("add_self_task_autoreminder") && logged_user()->getId() == $task->getAssignedToContactId()) //if the user is going to set up reminders for his own tasks
                            || (user_config_option("add_task_autoreminder") && logged_user()->getId() != $task->getAssignedToContactId())) { //if the user is going to set up reminders for tasks assigned to its colleagues			
                        $reminder = new ObjectReminder();
                        $def = explode(",", user_config_option("reminders_tasks"));
                        $minutes = $def[2] * $def[1];
                        $reminder->setMinutesBefore($minutes);
                        $reminder->setType($def[0]);
                        $reminder->setContext("due_date");
                        $reminder->setObject($task);
                        $reminder->setUserId(0);
                        $date = $task->getDueDate();
                        if ($date instanceof DateTimeValue) {
                            $rdate = new DateTimeValue($date->getTimestamp() - $minutes * 60);
                            $reminder->setDate($rdate);
                        }
                        $reminder->save();
                    }
                }

                if ($type_related == "all" || $type_related == "news") {
                    $task_data['members'] = $member_ids;
                    unset($task_data['due_date']);
                    unset($task_data['use_due_time']);
                    unset($task_data['start_date']);
                    unset($task_data['use_start_time']);
                    $this->repetitive_tasks_related($task, "edit", $type_related, $task_data);
                }

                //for calculate member status we save de task again after the object have the members
                $task->save();

                $cp_values_to_save = array_var($task_data, 'custom_property_values');
                if (is_array($cp_values_to_save) && count($cp_values_to_save) > 0) {
                    $this->saveInlineCustomPropertyValues($task, $cp_values_to_save);
                }

                DB::commit();

                // notify asignee
                if ((array_var($task_data, 'notify') == 'true' && $send_edit == false) || (user_config_option("can notify from quick add") && !user_config_option("show_notify_checkbox_in_quick_add") && $send_edit == false && !array_var($task_data, 'notify') == 'false')) {
                    try {
                        Notifier::taskAssigned($task);
                    } catch (Exception $e) {
                        Logger::log('Error sending notifications for task: ' . $task->getId());
                    } // try
                }

                $isSailent = true;
                if (array_var($task_data, 'notify') == 'true')
                    $isSailent = false;
                ApplicationLogs::createLog($task, ApplicationLogs::ACTION_EDIT, false, $isSailent, true, $log_info);

                $subs = array();
                $subtasks = $task->getAllSubTasks(); // findAll

                foreach ($subtasks as $sub) {
                    //control date parent whit subtask
                    if (array_var($task_data, 'control_dates') == "father") {
                        if ($sub->getStartDate() instanceof DateTimeValue) {
                            if ($task->getStartDate() instanceof DateTimeValue) {
                                if ($task->getStartDate()->getTimestamp() > $sub->getStartDate()->getTimestamp()) {
                                    $sub->setStartDate($task->getStartDate());
                                }
                            }
                        } else {
                            if ($task->getStartDate() instanceof DateTimeValue)
                                $sub->setStartDate($task->getStartDate());
                        }
                        $sub->setUseStartTime($task->getUseStartTime());
                        if ($sub->getDueDate() instanceof DateTimeValue) {
                            if ($task->getDueDate() instanceof DateTimeValue) {
                                if ($task->getDueDate()->getTimestamp() < $sub->getDueDate()->getTimestamp()) {
                                    $sub->setDueDate($task->getDueDate());
                                }
                            }
                        } else {
                            if ($task->getDueDate() instanceof DateTimeValue) {
                                $sub->setDueDate($task->getDueDate());
                            }
                        }
                        $sub->setUseDueTime($task->getUseDueTime());
                        $sub->save();
                        $subtasks_changed = true;
                    }
                }
                if ($subtasks_changed) {
                    foreach ($subtasks as $sub) {
                        $subs[] = $sub->getArrayInfo();
                    }
                }
                return $subs;
            } catch (Exception $e) {
                DB::rollback();
                flash_error($e->getMessage());
                ajx_extra_data(array(
                    'errorCode' => 1,
                    'errorMessage' => $e->getMessage(),
                ));
            } // try
        } // if
    }

    function get_task_data() {
        ajx_current("empty");
        $id = get_id();
        $task = ProjectTasks::instance()->findById($id);
        if ($task instanceof ProjectTask && $task->canView(logged_user())) {
            $data = array('id' => $id);
            if (array_var($_REQUEST, 'desc')) {
                $desc = $task->getText();
                $data['desc'] = $desc;
            }

            if (array_var($_REQUEST, 'task_info')) {
                $task_info = $task->getArrayInfo();
                Hook::fire('get_additional_calculated_task_info', array('task' => $task), $task_info);
                $data['task'] = $task_info;
            }
        }
        ajx_extra_data($data);
    }

    function get_task_descriptions() {
        ajx_current("empty");
        $ids = explode(',', $_REQUEST['ids']);
        foreach ($ids as $k => &$id) {
            if (!is_numeric($id))
                $id = 0;
        }

        $data = array();
        if (is_array($ids) && count($ids) > 0) {
            $rows = DB::executeAll("SELECT object_id, `text` FROM " . TABLE_PREFIX . "project_tasks WHERE object_id IN (" . implode(',', $ids) . ")");
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $data['t' . $row['object_id']] = $row['text'];
                }
            }
        }
        ajx_extra_data(array('descriptions' => $data));
    }

    function multi_task_action() {
        ajx_current("empty");
        $ids = explode(',', array_var($_POST, 'ids'));
        $action = array_var($_POST, 'action');
        $options = array_var($_POST, 'options');

        if (!is_array($ids) || trim(array_var($_POST, 'ids')) == '' || count($ids) <= 0) {
            flash_error(lang('no items selected'));
            return;
        }

		// let ObjectController handle the trash operations 
        // if the task is not repetitive and more tasks needs to be deleted
		if ($action == 'delete' && !($options == "news" || $options == "all")) {
			$object_controller = new ObjectController();
			$object_controller->trash();
			ajx_current("reload");
			return;
		}

        $count_tasks = ProjectTasks::instance()->count('object_id in (' . implode(',', $ids) . ')');
        $tasksToReturn = array();
        $subt_info = array();
        $showSuccessMessage = true;
        $additional_error_message_info = "";
        $pending_subtasks_after_complete = array();

        $application_logs = array();
        try {
            DB::beginWork();
            $all_tasks = array();
            foreach ($ids as $id) {
                $task = Objects::findObject($id);
                if (!$task instanceof ProjectTask)
                    continue;
                $task->setDontMakeCalculations(true); // all the calculations should be after all tasks are saved
                $all_tasks[] = $task;
                
                // to use when saving the application log
                $old_content_object = $task->generateOldContentObjectData();
            	
                switch ($action) {
                    case 'complete':
                        if ($task->canEdit(logged_user())) {

                        	$result = $task->completeTask();
                            $log_info = $result['log_info'];
							if ($result['save_log']) {
								$application_logs[] = array($task, ApplicationLogs::ACTION_CLOSE, false, false, true, substr($log_info, 0, -1));
							}

                            $has_pending_sub = false;
                            foreach ($task->getAllSubTasks() as $sub) {
                                $tasksToReturn[] = $sub->getArrayInfo();
                                if ($sub->getCompletedById() == 0)
                                    $has_pending_sub = true;
                            }
                            if ($has_pending_sub) {
                                $pending_subtasks_after_complete[] = $task->getId();
                            }
                            $tasksToReturn[] = $task->getArrayInfo();
                        }
                        break;
                    case 'delete':
                        if ($task->canDelete(logged_user())) {
                            $tasksToReturn[] = $task->getArrayInfo();
                            $task->trash();
                            $application_logs[] = array($task, ApplicationLogs::ACTION_TRASH);
                            if ($options == "news" || $options == "all") {
                                $tasksToReturn_related = $this->repetitive_tasks_related($task, "delete", $options);
                                foreach ($tasksToReturn_related as $tasksToReturn_rel) {
                                    $tasksToReturn[] = array('id' => $tasksToReturn_rel);
                                }
                            }
                        }
                        break;
                    case 'archive':
                        if ($task->canEdit(logged_user())) {
                            $tasksToReturn[] = $task->getArrayInfo();
                            $task->archive();
                            $application_logs[] = array($task, ApplicationLogs::ACTION_ARCHIVE);
                            if ($options == "news" || $options == "all") {
                                $tasksToReturn_related = $this->repetitive_tasks_related($task, "archive", $options);
                                foreach ($tasksToReturn_related as $tasksToReturn_rel) {
                                    $tasksToReturn[] = array('id' => $tasksToReturn_rel);
                                }
                            }
                        }
                        break;
                    case 'start_work':
                        if (Timeslot::canStartNewTimeEntry($task, logged_user())) {
                            $timeslot = $task->addTimeslot(logged_user());
                            $application_logs[] = array($timeslot, ApplicationLogs::ACTION_OPEN, false, true);
                            $tasksToReturn[] = $task->getArrayInfo();
                            $showSuccessMessage = false;
                        }
                        break;
                    case 'close_work':
                        if ($task->canAddTimeslot(logged_user())) {
                            $timeslot = $task->closeTimeslots(logged_user(), array_var($_POST, 'options'));
                            $application_logs[] = array($timeslot, ApplicationLogs::ACTION_CLOSE, false, true);
                            $showSuccessMessage = false;
                            $task->calculatePercentComplete();
                            $tasksToReturn[] = $task->getArrayInfo();
                            Hook::fire('after_timer_closed', $timeslot, $ret);
			            	Hook::fire('calculate_estimated_and_executed_financials', array(), $task);
                        }
                        break;

                    case 'cancel_work':
                        if ($task->canAddTimeslot(logged_user())) {
                            $task->deleteTimeslots(logged_user());
                            $tasksToReturn[] = $task->getArrayInfo();
                            $showSuccessMessage = false;
                        }
                        break;
                    case 'pause_work':
                        if ($task->canAddTimeslot(logged_user())) {
                            $task->pauseTimeslots(logged_user());
                            $tasksToReturn[] = $task->getArrayInfo();
                            $showSuccessMessage = false;
                        }
                        break;
                    case 'resume_work':
                        if ($task->canAddTimeslot(logged_user())) {
                            $task->resumeTimeslots(logged_user());
                            $tasksToReturn[] = $task->getArrayInfo();
                            $showSuccessMessage = false;
                        }
                        break;
                    case 'reassign_tasks':
                        if (can_manage_tasks(logged_user()) && $task->canEdit(logged_user())) {
                            $user_id = array_var($_POST, 'reassign_to');
                            $user = Contacts::instance()->findById($user_id);

                            if ($user instanceof Contact && $user->isUser()) {

                                if (!can_task_assignee($user)) {
                                    $additional_error_message_info .= "\n - " . lang('task x cant be assigned to user y', $task->getName(), $user->getName());
                                } else {
                                    $task->setAssignedToContactId($user->getId());
                                    Hook::fire('calculate_estimated_and_executed_financials', array(), $task);
                                    $task->save();
                                    apply_default_task_subscribers_on_edit($task);
                                    $tasksToReturn[] = $task->getArrayInfo();
                                    $application_logs[] = array($task, ApplicationLogs::ACTION_EDIT, false, array_var($_POST, 'send_subs_notifications'));

                                    if (array_var($_POST, 'send_assigned_to_notification')) {
                                        Notifier::taskAssigned($task);
                                    }
                                }
                            } else {
                                $task->setAssignedToContactId(0);
                                Hook::fire('calculate_estimated_and_executed_financials', array(), $task);
                                $task->save();
                                apply_default_task_subscribers_on_edit($task);
                                $tasksToReturn[] = $task->getArrayInfo();
                                $application_logs[] = array($task, ApplicationLogs::ACTION_EDIT, false, array_var($_POST, 'send_subs_notifications'));
                            }
                        }
                        break;
                    case 'push_tasks_dates':
                        if ($task->canEdit(logged_user())) {
                            $time_push = 0;
                            $time = array_var($_POST, 'time');

                            if (isset($time["days"]) && (int) $time["days"] != 0) {
                                $time_push = (int) $time["days"] * 24;
                            }

                            if (config_option('use_time_in_task_dates')) {
                                if (isset($time["hours"]) && (int) $time["hours"] != 0) {
                                    $time_push += (int) $time["hours"];
                                }
                            }

                            if (user_config_option('pushUseWorkingDays') != isset($time["use_only_working_days"])) {
                                set_user_config_option('pushUseWorkingDays', $time["use_only_working_days"], logged_user()->getId());
                            }

                            if ($time_push != 0) {
                                $dd = $task->getDueDate() instanceof DateTimeValue ? $task->getDueDate() : null;
                                $sd = $task->getStartDate() instanceof DateTimeValue ? $task->getStartDate() : null;

                                if ($dd) {
                                    $time_push_dd = $time_push;
                                    Hook::fire('task_push_dates_calculation', array('date' => $dd, 'only_working_days' => $time["use_only_working_days"]), $time_push_dd);
                                    $task->setDueDate($dd->advance($time_push_dd * 3600, false));
                                }
                                if ($sd) {
                                    $time_push_sd = $time_push;
                                    Hook::fire('task_push_dates_calculation', array('date' => $sd, 'only_working_days' => $time["use_only_working_days"]), $time_push_sd);
                                    $task->setStartDate($sd->advance($time_push_sd * 3600, false));
                                }
                            }
                            $task->save();
                            $tasksToReturn[] = $task->getArrayInfo();
                            $showSuccessMessage = false;
                        }
                        break;
                    case 'markasread':
                        $task->setIsRead(logged_user()->getId(), true);
                        $tasksToReturn[] = $task->getArrayInfo();
                        $showSuccessMessage = false;
                        break;
                    case 'markasunread':
                        $task->setIsRead(logged_user()->getId(), false);
                        $tasksToReturn[] = $task->getArrayInfo();
                        $showSuccessMessage = false;
                        break;
                    case 'markasbillable':
                        $task->setColumnValue('is_billable', 1);
                        $task->save();
                        $tasksToReturn[] = $task->getArrayInfo();
                        $showSuccessMessage = false;
                        break;
                    case 'markasnonbillable':
                        $task->setColumnValue('is_billable', 0);
                        $task->save();
                        $tasksToReturn[] = $task->getArrayInfo();
                        $showSuccessMessage = false;
                        break;
                    default:
                        //DB::rollback();
                        flash_error(lang('invalid action'));
                        return;
                } // end switch
            } // end foreach
 
            $ignored = null;
            Hook::fire('after_multi_object_action', array('objects' => $all_tasks, 'action' => $action, 'options' => $options), $ignored);

            DB::commit();

            foreach ($application_logs as $log) {
                if (count($log) >= 2 && $log[0] instanceof ApplicationDataObject) {
                    call_user_func_array('ApplicationLogs::createLog', $log);
                }
            }

            // ask to complete pending subtasks of completed tasks
            if (count($pending_subtasks_after_complete) > 0) {
                evt_add('ask to complete subtasks', array('parent_id' => implode(',', $pending_subtasks_after_complete)));
            }

            if (count($tasksToReturn) < $count_tasks) {
                flash_error(lang('tasks updated') . '. ' . lang('some tasks could not be updated due to permission restrictions') . $additional_error_message_info);
            } else if ($showSuccessMessage) {
                flash_success(lang('tasks updated'));
            }
            if (count($subt_info) > 0) {
                ajx_extra_data(array("tasks" => $tasksToReturn, 'subtasks' => $subt_info));
            } else {
                ajx_extra_data(array('tasks' => $tasksToReturn));
            }
        } catch (Exception $e) {
            DB::rollback();
            flash_error($e->getMessage());
        }
    }

    /**
     * Whether subtasks should be constrained by the active status filter.
     *
     * NOTE: despite the "ClosedSubtasks" wording of the preference name, this applies to
     * ANY status filter (overdue, today, active, subscribed, etc.), not only completed
     * subtasks. The preference name is kept for the originally reported Open/Pending case;
     * the user-facing label ("Show subtasks outside status filter") reflects the real scope.
     *
     * @param int|null $status Status filter value, or null to read the saved user preference.
     * @return bool
     */
    private function shouldFilterSubtasksByStatus($status = null) {
        if (is_null($status)) {
            $status = (int) user_config_option('task panel status', 2);
        } else {
            $status = (int) $status;
        }

        return $status !== 2 && !user_config_option('tasksShowClosedSubtasksWithStatusFilter', 1);
    }

    private function getSubtasksStatusExtraConditions($status = null) {
        if (!$this->shouldFilterSubtasksByStatus($status)) {
            return '';
        }

        if (is_null($status)) {
            $status = (int) user_config_option('task panel status', 2);
        } else {
            $status = (int) $status;
        }

        return $this->getTaskStatusConditionSql($status);
    }

    private function getTaskStatusConditionSql($status) {
        $status = (int) $status;
        $task_status_condition = "";

        $now_date = DateTimeValueLib::now();
        $now_date->advance(logged_user()->getUserTimezoneValue());
        $now = $now_date->format('Y-m-d 00:00:00');
        $now_end = $now_date->format('Y-m-d 23:59:59');

        switch ($status) {
            case 0: // Incomplete tasks
                $task_status_condition = " AND `e`.`completed_on` = " . DB::escape(EMPTY_DATETIME);
                break;
            case 1: // Complete tasks
                $task_status_condition = " AND `e`.`completed_on` > " . DB::escape(EMPTY_DATETIME);
                break;
            case 10: // Active tasks
                $task_status_condition = " AND (SELECT COUNT(ts.object_id) FROM " . TABLE_PREFIX . "timeslots ts WHERE ts.rel_object_id=o.id AND ts.end_time = '" . EMPTY_DATETIME . "') > 0";
                break;
            case 11: // Overdue tasks
                $task_status_condition = " AND `e`.`completed_on` = " . DB::escape(EMPTY_DATETIME) . " AND `e`.`due_date` < '$now' AND `e`.`due_date` != " . DB::escape(EMPTY_DATETIME);
                break;
            case 12: // Today tasks
                $task_status_condition = " AND `e`.`completed_on` = " . DB::escape(EMPTY_DATETIME);
                $task_status_condition .= " AND (((`e`.`start_date` BETWEEN '" . $now . "' AND '" . $now_end . "') AND `e`.`start_date` != " . DB::escape(EMPTY_DATETIME) . ") OR ((`e`.`due_date` BETWEEN '" . $now . "' AND '" . $now_end . "') AND `e`.`due_date` != " . DB::escape(EMPTY_DATETIME) . "))";
                break;
            case 13: // Today + Overdue tasks
                $task_status_condition = " AND `e`.`completed_on` = " . DB::escape(EMPTY_DATETIME) . " AND `e`.`due_date` <= '$now_end'";
                break;
            case 14: // Without due date
                $task_status_condition = " AND `e`.`due_date` = " . DB::escape(EMPTY_DATETIME);
                break;
            case 15: // Upcoming tasks
                $task_status_condition = " AND `e`.`due_date` >= " . DB::escape($now) . " AND `e`.`completed_on` = " . DB::escape(EMPTY_DATETIME);
                break;
            case 20: // Actives task by current user
                $task_status_condition = " AND `e`.`completed_on` = " . DB::escape(EMPTY_DATETIME) . " AND `e`.`start_date` <= '$now' AND `e`.`assigned_to_contact_id` = " . logged_user()->getId();
                break;
            case 21: // Subscribed tasks by current user
                $res20 = DB::execute("SELECT object_id FROM " . TABLE_PREFIX . "object_subscriptions WHERE `contact_id` = " . logged_user()->getId());
                $subs_rows = $res20->fetchAll();
                $subs = array();
                foreach ($subs_rows as $row) {
                    $subs[] = (int) $row['object_id'];
                }
                unset($res20, $subs_rows, $row);
                if (empty($subs)) {
                    $task_status_condition = " AND 1=0";
                } else {
                    $task_status_condition = " AND `e`.`completed_on` = " . DB::escape(EMPTY_DATETIME) . " AND `o`.`id` IN(" . implode(',', $subs) . ")";
                }
                break;
            case 2: // All tasks
                break;
            default:
                throw new Exception('Task status "' . $status . '" not recognised');
        }

        return $task_status_condition;
    }

    /**
     * Turn a saved tasksDateStart/tasksDateEnd preference into a MySQL datetime bound.
     * user_config_option() returns the raw string (e.g. "2026-08-01 00:00:00"), not a DateTimeValue.
     * Empty 0000-00-00 defaults must not become a real filter (they parse to a negative year).
     */
    private function savedTaskDateFilterBound($saved_date) {
        if ($saved_date instanceof DateTimeValue) {
            return $saved_date->getTimestamp() > 0 ? $saved_date->toMySQL() : EMPTY_DATETIME;
        }
        $saved_str = is_string($saved_date) ? trim($saved_date) : '';
        if ($saved_str === '' || $saved_str === EMPTY_DATETIME) {
            return EMPTY_DATETIME;
        }
        $ts = strtotime($saved_str);
        return ($ts !== false && $ts > 0) ? $saved_str : EMPTY_DATETIME;
    }

    private function get_tasks_request_conditions() {
        // get query parameters, save user preferences if necessary
        $status = array_var($_REQUEST, 'status', null);
        if (is_null($status) || $status == '') {
            $status = user_config_option('task panel status', 2);
        } else
        if (user_config_option('task panel status') != $status) {
            set_user_config_option('task panel status', $status, logged_user()->getId());
        }

        $previous_filter = user_config_option('task panel filter', 'no_filter');

        // values to persist in user config when the date filters change (empty datetime when the filter is empty or reset)
        $copFromDate = EMPTY_DATETIME;
        $copToDate = EMPTY_DATETIME;

        $filter_from_date = getDateValue(array_var($_REQUEST, 'from_date'));
        if ($filter_from_date instanceof DateTimeValue) {
            $copFromDate = $filter_from_date;
            $filter_from_date = $filter_from_date->toMySQL();
        }

        $tasks_from_date = '';

        $filter_to_date = getDateValue(array_var($_REQUEST, 'to_date'));
        if ($filter_to_date instanceof DateTimeValue) {
            $copToDate = $filter_to_date;
            $filter_to_date = $filter_to_date->toMySQL();
        }
        $tasks_to_date = '';

        // only apply saved task dates filters if dates filter inputs are enabled
        if (user_config_option('tasksUseDateFilters')) {
            if (user_config_option('tasksDateStart') != $filter_from_date) {
                if ($filter_from_date != EMPTY_DATETIME || array_var($_REQUEST, 'resetDateStart')) {
                    set_user_config_option('tasksDateStart', $copFromDate, logged_user()->getId());
                } else {
                    // AJAX listing does not send from_date; reuse the saved preference.
                    // Ignore the 0000-00-00 default so new users are not filtered to an empty list.
                    $filter_from_date = $this->savedTaskDateFilterBound(user_config_option('tasksDateStart'));
                }
            }

            if (user_config_option('tasksDateEnd') != $filter_to_date) {
                if ($filter_to_date != EMPTY_DATETIME || array_var($_REQUEST, 'resetDateEnd')) {
                    set_user_config_option('tasksDateEnd', $copToDate, logged_user()->getId());
                } else {
                    $filter_to_date = $this->savedTaskDateFilterBound(user_config_option('tasksDateEnd'));
                }
            }
        }

		// if filter is empty then use empty datetime constant to prevent wrong filter initialization with now()
		if ($filter_from_date == '') {
			$filter_from_date = EMPTY_DATETIME;
		}
		if ($filter_to_date == '') {
			$filter_to_date = EMPTY_DATETIME;
		}
		// ---

        if ((($filter_from_date != EMPTY_DATETIME)) || (($filter_to_date != EMPTY_DATETIME))) {
            if (($filter_from_date != EMPTY_DATETIME)) {
                $dateFrom = DateTimeValueLib::dateFromFormatAndString(DATE_MYSQL, $filter_from_date);
                $dateFrom->advance(logged_user()->getUserTimezoneValue() * -1);
                $dateFrom = $dateFrom->toMySQL();
            }
            if (($filter_to_date != EMPTY_DATETIME)) {
                $dateTo = DateTimeValueLib::dateFromFormatAndString(DATE_MYSQL, $filter_to_date);
                $dateTo->setHour(23);
                $dateTo->setMinute(59);
                $dateTo->setSecond(59);
                $dateTo->advance(logged_user()->getUserTimezoneValue() * -1);
                $dateTo = $dateTo->toMySQL();
            }
            if ((($filter_from_date != EMPTY_DATETIME)) && (($filter_to_date != EMPTY_DATETIME))) {

                $tasks_from_date = " AND (((`e`.`start_date` BETWEEN '" . $dateFrom . "' AND '" . $dateTo . "') AND `e`.`start_date` != " . DB::escape(EMPTY_DATETIME) . ") OR ((`e`.`due_date` BETWEEN '" . $dateFrom . "' AND '" . $dateTo . "') AND `e`.`due_date` != " . DB::escape(EMPTY_DATETIME) . "))";
            } elseif (($filter_from_date != EMPTY_DATETIME)) {
                $tasks_from_date = " AND (`e`.`start_date` > '" . $dateFrom . "' OR `e`.`due_date` > '" . $dateFrom . "') ";
            } else {

                $tasks_from_date = "AND ((`e`.`start_date` < '" . $dateTo . "' AND `e`.`start_date` != " . DB::escape(EMPTY_DATETIME) . ") OR (`e`.`due_date` < '" . $dateTo . "' AND `e`.`due_date` != " . DB::escape(EMPTY_DATETIME) . "))";
            }
        } else {
            $tasks_from_date = "";
        }
        $filter = array_var($_REQUEST, 'filter');
        if (is_null($filter) || $filter == '') {
            $filter = $previous_filter;
        } else if ($previous_filter != $filter) {
            set_user_config_option('task panel filter', $filter, logged_user()->getId());
        }

        if ($filter != 'no_filter') {
            $filter_value = array_var($_REQUEST, 'fval');
            if (is_null($filter_value) || $filter_value == '') {
                $filter_value = user_config_option('task panel filter value', null, logged_user()->getId());
                set_user_config_option('task panel filter value', $filter_value, logged_user()->getId());
                $filter = $previous_filter;
                set_user_config_option('task panel filter', $filter, logged_user()->getId());
            } else
            if (user_config_option('task panel filter value') != $filter_value) {
                set_user_config_option('task panel filter value', $filter_value, logged_user()->getId());
            }
        }
        /* 	$isJson = array_var($_GET,'isJson',false);
          if ($isJson) ajx_current("empty");
         */
        $template_condition = "`e`.`is_template` = 0 ";

        //Get the task query conditions
        $task_filter_condition = "";

        switch ($filter) {
            case 'assigned_to':
                $assigned_to = $filter_value;
                if ($assigned_to > 0) {
                    $task_filter_condition = " AND (`assigned_to_contact_id` = " . $assigned_to . ") ";
                } else {
                    if ($assigned_to == -1)
                        $task_filter_condition = " AND `assigned_to_contact_id` = 0";
                }
                break;
            case 'assigned_by':
                if ($filter_value != 0) {
                    $task_filter_condition = " AND  `assigned_by_id` = " . $filter_value . " ";
                }
                break;
            case 'created_by':
                if ($filter_value != 0) {
                    $task_filter_condition = " AND  o.`created_by_id` = " . $filter_value . " ";
                }
                break;
            case 'completed_by':
                if ($filter_value != 0) {
                    $task_filter_condition = " AND  e.`completed_by_id` = " . $filter_value . " ";
                }
                break;
            case 'milestone':
                $task_filter_condition = " AND  `milestone_id` = " . $filter_value . " ";
                break;
            case 'priority':
                $task_filter_condition = " AND  `priority` = " . $filter_value . " ";
                break;
            case 'subtype':
                if ($filter_value != 0) {
                    $task_filter_condition = " AND  `object_subtype` = " . $filter_value . " ";
                }
                break;
            case 'subscribed_to':
                if ($filter_value > 0) {
                    /*$res20 = DB::execute("SELECT object_id FROM " . TABLE_PREFIX . "object_subscriptions WHERE `contact_id` = " . $filter_value);
                    $subs_rows = $res20->fetchAll($res20);
                    $subs = array();
                    if (count($subs_rows) > 0) {
                        foreach ($subs_rows as $row)
                            $subs[] = $row['object_id'];
                        unset($res20, $subs_rows, $row);
                        if (count($subs) > 0) {
                            $task_filter_condition = ($status==1 ? "" : " AND `e`.`completed_on` = " . DB::escape(EMPTY_DATETIME)) . " AND `o`.`id` IN(" . implode(',', $subs) . ")";
                        }
                    } else {
                        $task_filter_condition = ($status==1 ? "" : " AND `e`.`completed_on` = " . DB::escape(EMPTY_DATETIME)) . " AND `o`.`id` = -1";
                    }
                    */
                    $subscribed_to_subquery = "SELECT object_id FROM " . TABLE_PREFIX . "object_subscriptions WHERE `contact_id` = " . $filter_value;
                    $task_filter_condition = ($status==1 ? "" : " AND `e`.`completed_on` = " . DB::escape(EMPTY_DATETIME)) . " AND `o`.`id` IN(" . $subscribed_to_subquery . ")";
                }
                break;
            case 'no_filter':
                $task_filter_condition = "";
                break;
            default:
                $result = null;
                Hook::fire('additional_task_list_filter_conditions', array('filter' => $filter, 'filter_value' => $filter_value), $result);
                if (!$result) {
                    flash_error(lang('task filter criteria not recognised', $filter));
                } else {
                    $task_filter_condition = implode(' ', array_var($result, 'conditions', array()));
                }
        }

        $task_status_condition = $this->getTaskStatusConditionSql($status);

        $task_assignment_conditions = "";
        if (!SystemPermissions::userHasSystemPermission(logged_user(), 'can_see_assigned_to_other_tasks')) {
            $task_assignment_conditions = " AND assigned_to_contact_id = " . logged_user()->getId();
        }

        $conditions = "AND $template_condition $task_filter_condition $task_status_condition $task_assignment_conditions $tasks_from_date";

        $data = array();
        $data['conditions'] = $conditions;
        $data['filterValue'] = isset($filter_value) ? $filter_value : '';
        $data['filter'] = $filter;
        $data['status'] = $status;
        $data['limit'] = array_var($_REQUEST, 'limit', user_config_option('task_display_limit', 999));
        return $data;
    }

    //TASK GROUP HELPER START
    private function cmpGroupOrder($a, $b) {
        return strcmp($a["group_order"], $b["group_order"]);
    }

    private function getGroupTotals($conditions, $join_on_extra = null) {
        // the gantt draws its group rows without totals
        if ($this->is_listing_for_gantt) {
            return array();
        }
        if (is_null($join_on_extra)) {
            $join_on_extra = "";
        }
        $totals = array();
        //group totals
        $join_params['join_type'] = "LEFT ";
        $join_params['table'] = TABLE_PREFIX . "timeslots";
        $join_params['jt_field'] = "rel_object_id";
        $join_params['e_field'] = "object_id";
        $join_params['on_extra'] = $join_on_extra;
 
        // Estimated time
        $total_estimated       = "SUM(time_estimate) AS group_time_estimate";
        $total_estimated_total = "SUM(total_time_estimate) AS group_total_time_estimate";

        // Worked time
        $total_worked = "SUM(total_worked_time) AS group_time_worked";

        //querys returning total worked time and total pending time
        //time worked is the addition of all timeslots minus the addition of all pauses
        $group_totals = ProjectTasks::instance()->listing(array(
            "select_columns" => array("time_estimate", "total_worked_time", "GREATEST(CONVERT(time_estimate, SIGNED INTEGER) - CONVERT(total_worked_time, SIGNED INTEGER), 0) AS remaining_time", "GREATEST(CONVERT(time_estimate, SIGNED INTEGER) - CONVERT(total_worked_time, SIGNED INTEGER), 0) AS pending"),
                "join_params" => $join_params,
                "extra_conditions" => $conditions,
                "group_by" => "e.`object_id`",
                "query_wraper_start" => "SELECT $total_estimated, $total_worked, COALESCE(SUM(pending), 0) AS group_time_pending FROM (",
                "query_wraper_end" => ") AS pending_calc",
                "count_results" => false,
                "fire_additional_data_hook" => false,
                "raw_data" => true,
            ))->objects;
		
        $group_time_estimate = is_null($group_totals[0]['group_time_estimate']) ? 0 : (int)$group_totals[0]['group_time_estimate'];

        // Total estimated time — sum of total_time_estimate for first-level tasks only (parent_id = 0).
        // GROUP BY deduplicates rows multiplied by the timeslots join.
        $total_time_estimate_totals = ProjectTasks::instance()->listing(array(
            "select_columns" => array("total_time_estimate"),
            "join_params" => $join_params,
            "extra_conditions" => $conditions . " AND e.`parent_id` = 0",
            "group_by" => "e.`object_id`",
            "query_wraper_start" => "SELECT $total_estimated_total FROM (",
            "query_wraper_end" => ") AS total_estimate_calc",
            "count_results" => false,
            "fire_additional_data_hook" => false,
            "raw_data" => true,
        ))->objects;

        $group_total_time_estimate = is_null($total_time_estimate_totals[0]['group_total_time_estimate']) ? 0 : (int)$total_time_estimate_totals[0]['group_total_time_estimate'];

        $group_time_worked = $group_totals[0]['group_time_worked'];
        $group_time_worked = is_null($group_time_worked) ? 0 : $group_time_worked;
        $group_time_remaining = $group_time_estimate - $group_time_worked;
        if ($group_time_remaining < 0) $group_time_remaining = 0;

        $group_time_pending = $group_totals[0]['group_time_pending'];
        if ($group_time_pending < 0) $group_time_pending = 0;

        // Overall group worked time includes subtasks time
        $group_overall_time_worked = $group_totals[0]['group_time_worked'];
        $group_overall_time_worked = is_null($group_overall_time_worked) ? 0 : $group_overall_time_worked;

        // Show totalEstimatedTime only when subtask structure is active AND every subtask of every
        // first-level task in this group is also present in this group.
        // FIND_IN_SET across all tasks is very expensive — skip entirely when the feature is off.
        $show_subtasks_structure = user_config_option('tasksShowSubtasksStructure') && !user_config_option('show_tasks_list_as_gantt');

        $all_subtasks_present = false;
        if ($show_subtasks_structure) {
            // Materialize all task IDs in this group into PHP to avoid the FIND_IN_SET antipattern.
            // FIND_IN_SET on parents_path (comma-separated string) cannot use indexes and causes O(n*m) scans.
            $all_tasks_sql = ProjectTasks::instance()->listing(array(
                "select_columns" => array("e.object_id"),
                "join_params" => $join_params,
                "extra_conditions" => $conditions,
                "group_by" => "e.`object_id`",
                "count_results" => false,
                "fire_additional_data_hook" => false,
                "raw_data" => true,
                "only_return_query_string" => true,
            ));
            $id_result = DB::execute("SELECT object_id FROM (" . $all_tasks_sql . ") AS t_ids");
            $id_rows = $id_result ? $id_result->fetchAll() : array();
            $group_task_ids = $id_rows ? array_column($id_rows, 'object_id') : array();

            if (!empty($group_task_ids)) {
                $ids_csv = implode(',', array_map('intval', $group_task_ids));
                // Any missing descendant chain has a topmost missing node whose direct parent IS in the
                // group, so a single parent_id IN (...) check is equivalent to checking all depths.
                // Uses the indexed parent_id column with LIMIT 1 for early exit.
                $missing = DB::executeOne("
                    SELECT 1 AS found
                    FROM `" . TABLE_PREFIX . "project_tasks` pt
                    INNER JOIN `" . TABLE_PREFIX . "objects` o ON o.id = pt.object_id
                    WHERE o.trashed_by_id = 0 AND o.archived_by_id = 0
                    AND pt.parent_id != 0
                    AND pt.parent_id IN ($ids_csv)
                    AND pt.object_id NOT IN ($ids_csv)
                    LIMIT 1
                ");
                $all_subtasks_present = ($missing === null || !isset($missing['found']));
            } else {
                $all_subtasks_present = true;
            }
        }

        $totals['estimatedTime']      = str_replace(',', ',<br>', DateTimeValue::FormatTimeDiff(new DateTimeValue(0), new DateTimeValue($group_time_estimate * 60), 'hm', 60));
        $totals['totalEstimatedTime'] = ($show_subtasks_structure && $all_subtasks_present)
            ? str_replace(',', ',<br>', DateTimeValue::FormatTimeDiff(new DateTimeValue(0), new DateTimeValue($group_total_time_estimate * 60), 'hm', 60))
            : "";

        $totals['worked_time'] = $group_time_worked;
        $totals['worked_time_string'] = ($group_time_worked <= 0) ? "" : str_replace(',', ',<br>', DateTimeValue::FormatTimeDiff(new DateTimeValue(0), new DateTimeValue($group_time_worked * 60), 'hm', 60));
        $totals['pending_time'] = $group_time_pending; 
        $totals['pending_time_string'] = ($group_time_pending <= 0) ? "" : str_replace(',', ',<br>', DateTimeValue::FormatTimeDiff(new DateTimeValue(0), new DateTimeValue($group_time_pending * 60), 'hm', 60));

        // Remaining time and Total remaining time
        $totals['remaining_time'] = $group_time_remaining;
        $totals['remaining_time_string'] = str_replace(',', ',<br>', DateTimeValue::FormatTimeDiff(new DateTimeValue(0), new DateTimeValue($group_time_remaining * 60), 'hm', 60));
        $totals['total_remaining_time'] = $group_time_remaining;
        $totals['total_remaining_time_string'] = str_replace(',', ',<br>', DateTimeValue::FormatTimeDiff(new DateTimeValue(0), new DateTimeValue($group_time_remaining * 60), 'hm', 60));


        // Overall worked time includes subtasks time
        $totals['overall_worked_time'] = $group_overall_time_worked;
        $totals['overall_worked_time_string'] = ($group_overall_time_worked <= 0) ? "" : str_replace(',', ',<br>', DateTimeValue::FormatTimeDiff(new DateTimeValue(0), new DateTimeValue($group_overall_time_worked * 60), 'hm', 60));

		// add more totals to the group for columns that are added by plugins, like the financial info
        Hook::fire('add_task_group_totals', array(
			'group_totals' => $group_totals, 
			'join_params' => $join_params,
			'conditions' => $conditions,
		), $totals);

        return $totals;
    }

    private function getDateGroups($date_field, $conditions, $show_more_conditions, $list_subtasks_cond, $only_totals = false, &$groups_offset = 0, $groups_count = 0, &$total_groups = 0) {
		if (!isset($show_more_conditions)) $show_more_conditions = array();
        $groupId = array_var($show_more_conditions, 'groupId');
        $start   = array_var($show_more_conditions, 'start', 0);
        $limit   = array_var($show_more_conditions, 'limit', user_config_option('noOfTasks'));

		$all_groups_conditions = $this->getDateGroupsConditions($date_field);
        $groups_conditions = $all_groups_conditions;

        // move to offset
        if ($groups_count > 0) {
        	$groups_conditions = array_slice($all_groups_conditions, $groups_offset, count($all_groups_conditions));
        }

        // Count total groups with tasks across all date buckets
        $total_groups = 0;
        foreach ($all_groups_conditions as $gc) {
            $cnt = ProjectTasks::instance()->listing(array(
                "select_columns" => array("COUNT(o.id) AS total"),
                "extra_conditions" => $conditions . " AND " . $gc['conditions'] . $list_subtasks_cond,
                "count_results" => false,
                "fire_additional_data_hook" => false,
                "raw_data" => true,
            ))->objects;
            if ($cnt[0]["total"] > 0) $total_groups++;
        }
        
        $groups_with_tasks = 0;

        $groups = array();
        foreach ($groups_conditions as $group_conditions) {
            if (!is_null($groupId) && $group_conditions['id'] != $groupId) {
                continue;
            }
            $group_conditions_cond = $conditions . " AND " . $group_conditions['conditions'];

            $group = ProjectTasks::instance()->listing(array(
                        "select_columns" => array("COUNT(o.id) AS total "),
                        "extra_conditions" => $group_conditions_cond . $list_subtasks_cond,
                        "count_results" => false,
						"fire_additional_data_hook" => false,
                        "raw_data" => true,
                    ))->objects;

            if ($group[0]["total"] > 0) {
                $group[0]["group_name"] = $group_conditions['group_name'];
                $group[0]["group_order"] = $group_conditions['group_order'];
                $group[0]["group_id"] = $group_conditions['id'];

                if (!$only_totals) {
                	$tasks_in_group = $this->getTasksInGroup($group_conditions_cond . $list_subtasks_cond, $start, $limit);
	                $group[0]['root_total'] = $tasks_in_group['total_roots_tasks'];
	                $group[0]['group_tasks'] = $tasks_in_group['tasks'];
                }

                //group totals
                $totals = $this->getGroupTotals($group_conditions_cond);
                foreach ($totals as $key => $total) {
                    $group[0][$key] = $total;
                }

                $groups[] = $group[0];
                
                $groups_with_tasks++;
                // when group count is reached -> finish iteration
                if ($groups_with_tasks >= $groups_count) {
                	break;
                }
            } else {
            	// advance offset if group has no tasks
            	$groups_offset++;
            }
        }

        return $groups;
    }

    private function getDateGroupsConditions($date_field) {
        $t_prefix = "`e`.";
        if ($date_field == 'created_on') {
            $t_prefix = "`o`.";
        }

        $unknown_group_name = $date_field;
        $date_field = $t_prefix . "`" . $date_field . "`";

        $date_groups = array();

        $current = DateTimeValueLib::now();
        $current->advance(logged_user()->getUserTimezoneValue());

        //Relative dates starts
        $relative = array();
        $relative['first_day_of_year'] = strToTime('first day of January this year', $current->getTimestamp());
        $relative['first_day_of_last_month'] = strToTime('first day of previous month', $current->getTimestamp());
        $relative['first_day_of_this_month'] = strToTime('first day of this month', $current->getTimestamp());
        $relative['first_day_of_last_week'] = strToTime('monday previous week', $current->getTimestamp());
        $relative['last_day_of_last_week'] = strToTime('sunday previous week', $current->getTimestamp());
        $relative['first_day_of_this_week'] = strToTime('monday this week', $current->getTimestamp());
        $relative['yesterday'] = strToTime('yesterday', $current->getTimestamp());
        $relative['today'] = strToTime('today', $current->getTimestamp());
        $relative['tomorrow'] = strToTime('tomorrow', $current->getTimestamp());
        $relative['last_day_of_this_week'] = strToTime('sunday this week', $current->getTimestamp());
        $relative['first_day_of_next_week'] = strToTime('monday next week', $current->getTimestamp());
        $relative['last_day_of_next_week'] = strToTime('sunday next week', $current->getTimestamp());
        $relative['last_day_of_this_month'] = strToTime('last day of this month', $current->getTimestamp());
        $relative['last_day_of_next_month'] = strToTime('last day of next month', $current->getTimestamp());
        $relative['last_day_of_next_3_months'] = strToTime('last day of +3 month', $current->getTimestamp());
        $relative['last_day_of_this_year'] = strToTime('last day of december this year', $current->getTimestamp());

        foreach ($relative as $key => &$value) {
            $value = DateTimeValueLib::makeFromString(date(DATE_MYSQL, $value));
            $value->beginningOfDay();
        }
        //Relative dates ends
        $relative_ends = array();
        foreach ($relative as $key => &$value) {
            $new_value = clone $value;
            $relative_ends[$key] = $new_value->endOfDay();
        }

        //if use_time_in_task_dates today condition is `due_date` >= '2015-03-04 02:00:00' AND `due_date` <= '2015-03-05 01:59:59' in GMT - 2
        //else today condition is `due_date` >= '2015-03-04 00:00:00' AND `due_date` <= '2015-03-04 23:59:59'
        //example date 04/03/2015
        if (config_option('use_time_in_task_dates') || $date_field == "`created_on`") {
            foreach ($relative as $key => &$value) {
                $value->advance(-logged_user()->getUserTimezoneValue());
            }

            foreach ($relative_ends as $key => &$value) {
                $value->advance(-logged_user()->getUserTimezoneValue());
            }
        }

        $not_empty_date = " AND " . $date_field . " <> '0000-00-00 00:00:00'";

        //before this year //check if last month is on last year
        $group_1 = array();
        $group_1['group_name'] = lang('before this year');
        $group_1['group_order'] = 1;
        $group_1['id'] = 'group_before_this_year';
        $condition = $relative['first_day_of_year'] < $relative['first_day_of_last_month'] ?
                $date_field . " < '" . $relative['first_day_of_year']->toMySQL() . "'" . $not_empty_date : 
                $date_field . " < '" . $relative['first_day_of_last_month']->toMySQL() . "'" . $not_empty_date;
        $group_1['conditions'] = $condition;
        $date_groups[] = $group_1;

        //this year (before last month)
        if ($relative['first_day_of_year'] < $relative['first_day_of_last_month']) {
            $group_2 = array();
            $group_2['group_name'] = lang('this year (before last month)');
            $group_2['group_order'] = 2;
            $group_2['id'] = 'group_this_year_before_last_month';
            $condition = $date_field . " >= '" . $relative['first_day_of_year']->toMySQL() . "'";
            $condition .= " AND " . $date_field . " < '" . $relative['first_day_of_last_month']->toMySQL() . "'";
            $group_2['conditions'] = $condition;
            $date_groups[] = $group_2;
        }

        //last month
        $group_3 = array();
        $group_3['group_name'] = lang('last month');
        $group_3['group_order'] = 3;
        $group_3['id'] = 'group_last_month';
        $condition = $date_field . " >= '" . $relative['first_day_of_last_month']->toMySQL() . "'";
        $condition .= $relative['first_day_of_this_month'] < $relative['first_day_of_last_week'] ?
                " AND " . $date_field . " < '" . $relative['first_day_of_this_month']->toMySQL() . "'" :
                " AND " . $date_field . " < '" . $relative['first_day_of_last_week']->toMySQL() . "'";
        $group_3['conditions'] = $condition;
        $date_groups[] = $group_3;

        //this month(before last week)
        if ($relative['first_day_of_this_month'] < $relative['first_day_of_last_week']) {
            $group_4 = array();
            $group_4['group_name'] = lang('this month(before last week)');
            $group_4['group_order'] = 4;
            $group_4['id'] = 'group_this_month_before_last_week';
            $condition = $date_field . " >= '" . $relative['first_day_of_this_month']->toMySQL() . "'";
            $condition .= " AND " . $date_field . " < '" . $relative['first_day_of_last_week']->toMySQL() . "'";
            $group_4['conditions'] = $condition;
            $date_groups[] = $group_4;
        }

        //last week (week start on monday and finish on sunday)
        $group_5 = array();
        $group_5['group_name'] = lang('last week');
        $group_5['group_order'] = 5;
        $group_5['id'] = 'group_last_week';
        $condition = $date_field . " >= '" . $relative['first_day_of_last_week']->toMySQL() . "'";
        $condition .= $relative['yesterday'] == $relative['last_day_of_last_week'] ? 
                " AND " . $date_field . " <= '" . $relative['last_day_of_last_week']->toMySQL() . "'" :
                " AND " . $date_field . " <= '" . $relative_ends['last_day_of_last_week']->toMySQL() . "'";
        $group_5['conditions'] = $condition;
        $date_groups[] = $group_5;
      
        //this week(before yesterday)
        if ($relative['first_day_of_this_week'] < $relative['yesterday']) {
            $group_6 = array();
            $group_6['group_name'] = lang('this week(before yesterday)');
            $group_6['group_order'] = 6;
            $group_6['id'] = 'group_this_week_before_yesterday';
            $condition = $date_field . " >= '" . $relative['first_day_of_this_week']->toMySQL() . "'";
            $condition .= " AND " . $date_field . " < '" . $relative['yesterday']->toMySQL() . "'";
            $group_6['conditions'] = $condition;
            $date_groups[] = $group_6;
        }

        //yesterday
        $group_7 = array();
        $group_7['group_name'] = lang('yesterday');
        $group_7['group_order'] = 7;
        $group_7['id'] = 'group_yesterday';
        $condition = $date_field . " >= '" . $relative['yesterday']->toMySQL() . "'";
        $condition .= " AND " . $date_field . " <= '" . $relative_ends['yesterday']->toMySQL() . "'";
        $group_7['conditions'] = $condition;
        $date_groups[] = $group_7;

        //today
        $group_8 = array();
        $group_8['group_name'] = lang('today');
        $group_8['group_order'] = 8;
        $group_8['id'] = 'group_today';
        $condition = $date_field . " >= '" . $relative['today']->toMySQL() . "'";
        $condition .= " AND " . $date_field . " <= '" . $relative_ends['today']->toMySQL() . "'";
        $group_8['conditions'] = $condition;
        $date_groups[] = $group_8;

        //tomorrow
        $group_9 = array();
        $group_9['group_name'] = lang('tomorrow');
        $group_9['group_order'] = 9;
        $group_9['id'] = 'group_tomorrow';
        $condition = $date_field . " >= '" . $relative['tomorrow']->toMySQL() . "'";
        $condition .= " AND " . $date_field . " <= '" . $relative_ends['tomorrow']->toMySQL() . "'";
        $group_9['conditions'] = $condition;
        $date_groups[] = $group_9;

        //this week(later tomorrow)
        if ($relative['tomorrow'] < $relative['last_day_of_this_week']) {
            $group_10 = array();
            $group_10['group_name'] = lang('this week(later tomorrow)');
            $group_10['group_order'] = 10;
            $group_10['id'] = 'group_this_week_later_tomorrow';
            $condition = $date_field . " > '" . $relative_ends['tomorrow']->toMySQL() . "'";
            $condition .= " AND " . $date_field . " <= '" . $relative_ends['last_day_of_this_week']->toMySQL() . "'";
            $group_10['conditions'] = $condition;
            $date_groups[] = $group_10;
        }

        //next week
        $group_11 = array();
        $group_11['group_name'] = lang('next week');
        $group_11['group_order'] = 11;
        $group_11['id'] = 'group_next_week';
        $condition = $relative['tomorrow'] == $relative['first_day_of_next_week'] ? 
                $date_field . " >= '" . $relative_ends['first_day_of_next_week']->toMySQL() . "'" :
                $date_field . " >= '" . $relative['first_day_of_next_week']->toMySQL() . "'";
        $condition .= " AND " . $date_field . " <= '" . $relative_ends['last_day_of_next_week']->toMySQL() . "'";
        $group_11['conditions'] = $condition;
        $date_groups[] = $group_11;

        //this month(after next week)
        if ($relative['last_day_of_next_week'] < $relative['last_day_of_this_month']) {
            $group_12 = array();
            $group_12['group_name'] = lang('this month(after next week)');
            $group_12['group_order'] = 12;
            $group_12['id'] = 'group_this_month_after_next_week';
            $condition = $date_field . " > '" . $relative_ends['last_day_of_next_week']->toMySQL() . "'";
            $condition .= " AND " . $date_field . " <= '" . $relative_ends['last_day_of_this_month']->toMySQL() . "'";
            $group_12['conditions'] = $condition;
            $date_groups[] = $group_12;
        }

        //next month  //before next week
        $group_13 = array();
        $group_13['group_name'] = lang('next month');
        $group_13['group_order'] = 13;
        $group_13['id'] = 'group_next_month';
        $condition = $relative['last_day_of_next_week'] < $relative['last_day_of_this_month'] ?
                $date_field . " > '" . $relative_ends['last_day_of_this_month']->toMySQL() . "'" :
                $date_field . " > '" . $relative_ends['last_day_of_next_week']->toMySQL() . "'";
        $condition .= " AND " . $date_field . " <= '" . $relative_ends['last_day_of_next_month']->toMySQL() . "'";
        $group_13['conditions'] = $condition;
        $date_groups[] = $group_13;

        //next three months(after next month)
        $group_14 = array();
        $group_14['group_name'] = lang('next three months(after next month)');
        $group_14['group_order'] = 14;
        $group_14['id'] = 'group_next_three_months_after_next_month';
        $condition = $date_field . " > '" . $relative_ends['last_day_of_next_month']->toMySQL() . "'";
        $condition .= " AND " . $date_field . " <= '" . $relative_ends['last_day_of_next_3_months']->toMySQL() . "'";
        $group_14['conditions'] = $condition;
        $date_groups[] = $group_14;

        //this year
        if ($relative['last_day_of_next_3_months'] < $relative['last_day_of_this_year']) {
            $group_15 = array();
            $group_15['group_name'] = lang('this year');
            $group_15['group_order'] = 15;
            $group_15['id'] = 'group_this_year';
            $condition = $date_field . " > '" . $relative_ends['last_day_of_next_3_months']->toMySQL() . "'";
            $condition .= " AND " . $date_field . " <= '" . $relative_ends['last_day_of_this_year']->toMySQL() . "'";
            $group_15['conditions'] = $condition;
            $date_groups[] = $group_15;
        }

        //after this year //before next three months
        $group_16 = array();
        $group_16['group_name'] = lang('after this year');
        $group_16['group_order'] = 16;
        $group_16['id'] = 'group_after_this_year';
        $condition = $relative['last_day_of_next_3_months'] < $relative['last_day_of_this_year'] ? 
                $date_field . " > '" . $relative_ends['last_day_of_this_year']->toMySQL() . "'" . $not_empty_date :
                $date_field . " > '" . $relative_ends['last_day_of_next_3_months']->toMySQL() . "'" . $not_empty_date;
        $group_16['conditions'] = $condition;
        $date_groups[] = $group_16;

        //no date EMPTY_DATETIME
        if ($unknown_group_name == 'due_date') {
            $unknown_group_name = 'without due date';
        } elseif ($unknown_group_name == 'start_date') {
            $unknown_group_name = 'without start date';
        } else {
            $unknown_group_name = 'without date';
        }
        $group_17 = array();
        $group_17['group_name'] = lang($unknown_group_name);
        $group_17['group_order'] = 17;
        $group_17['id'] = 'group_undefined';
        $group_17['conditions'] = $date_field . " = '" . EMPTY_DATETIME . "'";
        $date_groups[] = $group_17;

        return $date_groups;
    }

    private function getPriorityGroups($conditions, $show_more_conditions, $list_subtasks_cond, $only_totals = false, &$groups_offset = 0, $groups_count = 0, &$total_groups = 0) {
        $priority_field = "`priority`";
		if (!isset($show_more_conditions)) $show_more_conditions = array();
        $groupId = array_var($show_more_conditions, 'groupId');
        $start   = array_var($show_more_conditions, 'start', 0);
        $limit   = array_var($show_more_conditions, 'limit', user_config_option('noOfTasks'));
        
        if ($groups_offset < 4) {
        	$groups_offset += $groups_count;
        } else {
        	// dont reload the groups if already loaded
        	return array();
        }

        $groups = ProjectTasks::instance()->listing(array(
                    "sql_before_columns" => 'DISTINCT ',
                    "select_columns" => array($priority_field . " AS group_id ", $priority_field . " AS group_name ", "COUNT(o.id) AS total"),
                    "extra_conditions" => $conditions . $list_subtasks_cond,
                    "group_by" => " `group_name`",
                    "count_results" => false,
					"fire_additional_data_hook" => false,
                    "raw_data" => true,
                ))->objects;
		
		if (!$groups) $groups = array();
        $total_groups = count($groups);

        $more_group_ret = array();
        foreach ($groups as $key => $group) {
            if (!is_null($groupId) && $group['group_id'] != $groupId) {
                continue;
            }
            $group_conditions = " AND " . $priority_field . " = '" . $group['group_id'] . "'";
            if (!$only_totals) {
	            $tasks_in_group = $this->getTasksInGroup($conditions . $group_conditions . $list_subtasks_cond, $start, $limit);
	            $groups[$key]['root_total'] = $tasks_in_group['total_roots_tasks'];
	            $groups[$key]['group_tasks'] = $tasks_in_group['tasks'];
            }

            $groups[$key]['group_name'] = lang('priority ' . $group['group_id']);
            switch ($group['group_id']) {
                case 100:
                    $groups[$key]['group_icon'] = 'icon-list-todo priority-low';
                    $groups[$key]['group_order'] = 4;
                    break;
                case 200:
                    $groups[$key]['group_icon'] = 'icon-list-todo';
                    $groups[$key]['group_order'] = 3;
                    break;
                case 300:
                    $groups[$key]['group_icon'] = 'icon-list-todo priority-mid';
                    $groups[$key]['group_order'] = 2;
                    break;
                case 400:
                    $groups[$key]['group_icon'] = 'icon-list-todo priority-high';
                    $groups[$key]['group_order'] = 1;
                    break;
            }

            //group totals
            $totals = $this->getGroupTotals($conditions . $group_conditions);
            foreach ($totals as $total_key => $total) {
                $groups[$key][$total_key] = $total;
            }

            if (!is_null($groupId)) {
                $more_group_ret[] = $groups[$key];
            }
        }

        if (!is_null($groupId)) {
            return $more_group_ret;
        } else {
			if (isset($groups) && is_array($groups)) {
				usort($groups, array("TaskController", "cmpGroupOrder"));
			}
            return $groups;
        }
    }

    private function getMilestoneGroups($conditions, $show_more_conditions, $list_subtasks_cond, $include_empty_milestones = true, $only_totals = false, &$groups_offset = 0, $groups_count = 0, &$total_groups = 0) {
        $milestone_field = "`milestone_id`";
		if (!isset($show_more_conditions)) $show_more_conditions = array();
        $groupId = array_var($show_more_conditions, 'groupId');
        $start   = array_var($show_more_conditions, 'start', 0);
        $limit   = array_var($show_more_conditions, 'limit', user_config_option('noOfTasks'));

        $join_params['join_type'] = "LEFT ";
        $join_params['table'] = TABLE_PREFIX . "project_milestones";
        $join_params['jt_field'] = "object_id";
        $join_params['e_field'] = "milestone_id";
        $groups = ProjectTasks::instance()->listing(array(
                    "sql_before_columns" => 'DISTINCT ',
                    "select_columns" => array($milestone_field . " AS group_id ", $milestone_field . " AS group_name ", "COUNT(o.id) AS total"),
                    "extra_conditions" => $conditions . $list_subtasks_cond,
                    "group_by" => " `group_name`",
                    "order" => " ISNULL(`jt`.`due_date`), `jt`.`due_date`",
                    "order_dir" => 'ASC',
                    "join_params" => $join_params,
                    "count_results" => false,
					"fire_additional_data_hook" => false,
                    "raw_data" => true,
                ))->objects;
		
		if (!$groups) $groups = array();
        $total_groups = count($groups);
		if ($groups_count > 0) {
			$groups = array_slice($groups, $groups_offset, count($groups));
		}

        $more_group_ret = array();
        foreach ($groups as $key => $group) {
            if (!is_null($groupId) && $group['group_id'] != $groupId) {
                continue;
            }
            $group_conditions = " AND " . $milestone_field . " = '" . $group['group_id'] . "'";
            if (!$only_totals) {
	            $tasks_in_group = $this->getTasksInGroup($conditions . $group_conditions . $list_subtasks_cond, $start, $limit);
	            $groups[$key]['root_total'] = $tasks_in_group['total_roots_tasks'];
	            $groups[$key]['group_tasks'] = $tasks_in_group['tasks'];
            }
            
            if ($group['group_id'] > 0) {
                $milestone = ProjectMilestones::instance()->findById($group['group_id']);
                $groups[$key]['group_name'] = $milestone->getName();
            } else {
                $groups[$key]['group_name'] = lang('unclassified');
            }
            $groups[$key]['group_icon'] = 'ico-milestone';

            //group totals
            $totals = $this->getGroupTotals($conditions . $group_conditions);
            foreach ($totals as $total_key => $total) {
                $groups[$key][$total_key] = $total;
            }

            $more_group_ret[] = $groups[$key];
            
            if (count($more_group_ret) >= $groups_count) {
            	return $more_group_ret;
            }
        }

        if (user_config_option('tasksShowEmptyMilestones') && $include_empty_milestones) {
            //group totals
            $join_params['join_type'] = "LEFT ";
            $join_params['table'] = TABLE_PREFIX . "project_tasks";
            $join_params['jt_field'] = "milestone_id";
            $join_params['e_field'] = "object_id";

            $empty_milestones = ProjectMilestones::instance()->listing(array(
                        "select_columns" => array("`e`.`object_id` AS group_id ", "`name` AS group_name "),
                        "extra_conditions" => " AND `jt`.`object_id` IS NULL",
                        "join_params" => $join_params,
                        "count_results" => false,
                        "raw_data" => true,
                    ))->objects;

            foreach ($empty_milestones as $keym => $empty_milestone) {
                $empty_group = array();
                $empty_group['group_name'] = $empty_milestone['group_name'];
                $empty_group['group_id'] = $empty_milestone['group_id'];
                $empty_group['group_icon'] = 'ico-milestone';
                $empty_group['group_tasks'] = array();
                $more_group_ret[] = $empty_group;
            }
        }

        return $more_group_ret;
    }

    private function getUsersGroups($user_field, $conditions, $show_more_conditions, $list_subtasks_cond, $only_totals = false, &$groups_offset = 0, $groups_count = 0, &$total_groups = 0) {
        $unknown_text = 'unknown';
        switch ($user_field) {
            case 'assigned_to':
                $user_field = "assigned_to_contact_id";
                $unknown_text = 'unassigned';
                break;
            case 'created_by':
                $user_field = "o.created_by_id";
                break;
            case 'completed_by':
                $user_field = "completed_by_id";
                $unknown_text = 'pending';
                break;
            default:
                return array();
        }
		
		if (!isset($show_more_conditions)) $show_more_conditions = array();
        $groupId = array_var($show_more_conditions, 'groupId');
        $start   = array_var($show_more_conditions, 'start', 0);
        $limit   = array_var($show_more_conditions, 'limit', user_config_option('noOfTasks'));

		$join_params = array();
		$join_params['join_type'] = "LEFT ";
		$join_params['table'] = TABLE_PREFIX . "objects";
		$join_params['jt_field'] = "id";
		if (strpos($user_field, "o.") === 0) {
			// created_by_id lives on the objects table (alias o), not on project_tasks (alias e).
			// Use get_object_data so prepareJoinConditions prefixes the field with `o.` instead of `e.`
			$join_params['e_field'] = substr($user_field, 2);
			$join_params['get_object_data'] = true;
		} else {
			$join_params['e_field'] = $user_field;
		}
		$user_name_field = "jt.name";

        $groups = ProjectTasks::instance()->listing(array(
			"sql_before_columns" => 'DISTINCT ',
			"select_columns" => array($user_field . " AS group_id ", $user_name_field . " AS group_name ", "COUNT(o.id) AS total"),
			"extra_conditions" => $conditions . $list_subtasks_cond,
			"join_params" => $join_params,
			"group_by" => " `group_name`",
			"order" => "(" . $user_field . " = 0), `group_name`", // put unassigned at the end of the list
			"order_dir" => "ASC",
			"count_results" => false,
			"fire_additional_data_hook" => false,
			"raw_data" => true,
		))->objects;
		
		if (!$groups) $groups = array();
        $total_groups = count($groups);
        if ($groups_count > 0) {
        	$groups = array_slice($groups, $groups_offset, count($groups));
        }

        // Prefetch all contacts in one query to avoid N+1 per group
        $contact_ids = array();
        foreach ($groups as $group) {
            $id = (int) $group['group_id'];
            if ($id > 0) $contact_ids[] = $id;
        }
        $contacts_map = array();
        if (!empty($contact_ids)) {
            $fetched = Contacts::instance()->find(array('conditions' => 'o.id IN (' . implode(',', $contact_ids) . ')'));
            if ($fetched) {
                if (!is_array($fetched)) $fetched = array($fetched);
                foreach ($fetched as $c) {
                    $contacts_map[$c->getId()] = $c;
                }
            }
        }

        $more_group_ret = array();
        foreach ($groups as $key => $group) {
            if (!is_null($groupId) && $group['group_id'] != $groupId) {
                continue;
            }

            $group_conditions = " AND " . $user_field . " = '" . $group['group_id'] . "'";
            if (!$only_totals) {
	            $tasks_in_group = $this->getTasksInGroup($conditions . $group_conditions . $list_subtasks_cond, $start, $limit);
	            $groups[$key]['root_total'] = $tasks_in_group['total_roots_tasks'];
	            $groups[$key]['group_tasks'] = $tasks_in_group['tasks'];
            }

            $contact = isset($contacts_map[(int) $group['group_id']]) ? $contacts_map[(int) $group['group_id']] : null;
            if ($contact instanceof Contact) {
                $groups[$key]['group_name'] = $contact->getName();
                $groups[$key]['group_icon'] = 'ico-user';
            } else {
                $groups[$key]['group_name'] = lang($unknown_text);
                $groups[$key]['group_icon'] = 'ico-user';
            }

            //group totals
            $totals = $this->getGroupTotals($conditions . $group_conditions);
            foreach ($totals as $total_key => $total) {
                $groups[$key][$total_key] = $total;
            }

            $more_group_ret[] = $groups[$key];
            
            if (count($more_group_ret) >= $groups_count) {
            	break;
            }
        }

        return $more_group_ret;
        
    }

    private function getStatusGroups($conditions, $show_more_conditions, $list_subtasks_cond, $only_totals = false, &$groups_offset = 0, $groups_count = 0, &$total_groups = 0) {

		if (!isset($show_more_conditions)) $show_more_conditions = array();
        $groupId = array_var($show_more_conditions, 'groupId');
        $start   = array_var($show_more_conditions, 'start', 0);
        $limit   = array_var($show_more_conditions, 'limit', user_config_option('noOfTasks'));
        
        if ($groups_offset < 2) {
        	$groups_offset += $groups_count;
        } else {
        	// dont reload the groups if already loaded
        	return array();
        }

        $groups = ProjectTasks::instance()->listing(array(
                    "sql_before_columns" => 'DISTINCT ',
                    "select_columns" => array("(completed_by_id > 0) AS group_id ", "(completed_by_id > 0) AS group_name ", "COUNT(o.id) AS total"),
                    "extra_conditions" => $conditions . $list_subtasks_cond,
                    "group_by" => " `group_name`",
                    "count_results" => false,
					"fire_additional_data_hook" => false,
                    "raw_data" => true,
                ))->objects;

        $total_groups = count($groups);
        $more_group_ret = array();
        foreach ($groups as $key => $group) {
            if (!is_null($groupId) && $group['group_id'] != $groupId) {
                continue;
            }

            $group_conditions = "";
            if ($group['group_id']) {
                $group_conditions = " AND completed_by_id > 0 ";
                $groups[$key]['group_name'] = lang('complete');
                $groups[$key]['group_icon'] = 'ico-complete';
            } else {
                $group_conditions = " AND completed_by_id = 0 ";
                $groups[$key]['group_name'] = lang('incomplete');
                $groups[$key]['group_icon'] = 'ico-delete';
            }

            if ($group_conditions != "") {
            	if (!$only_totals) {
	                $tasks_in_group = $this->getTasksInGroup($conditions . $group_conditions . $list_subtasks_cond, $start, $limit);
	                $groups[$key]['root_total'] = $tasks_in_group['total_roots_tasks'];
	                $groups[$key]['group_tasks'] = $tasks_in_group['tasks'];
            	}
                //group totals
                $totals = $this->getGroupTotals($conditions . $group_conditions);
                foreach ($totals as $total_key => $total) {
                    $groups[$key][$total_key] = $total;
                }
            }

            if (!is_null($groupId)) {
                $more_group_ret[] = $groups[$key];
            }
        }

        if (!is_null($groupId)) {
            return $more_group_ret;
        } else {
            return $groups;
        }
    }


	private function getCustomPropertyGroups(CustomProperty $cp, $conditions, $show_more_conditions, $list_subtasks_cond, $only_totals = false, &$groups_offset = 0, $groups_count = 0, &$total_groups = 0) {
		if (!isset($show_more_conditions)) $show_more_conditions = array();
		$groupId = array_var($show_more_conditions, 'groupId');
		$start   = array_var($show_more_conditions, 'start', 0);
		$limit   = array_var($show_more_conditions, 'limit', user_config_option('noOfTasks'));

		$join_table_name = TABLE_PREFIX . "custom_property_values";

		if ($cp->getType() == 'display_member_property') {
			// These are transitive properties, so we need to get the value from the member custom property

			$ext_prop_id = $cp->getColumnValue('external_property_id');
			$exploded = explode('|', $ext_prop_id);
			$ext_ot_id = $exploded[0];
			$ext_cp_id = str_replace("cp_", "", $exploded[1]);
			$ext_cp = CustomProperties::instance()->findById($ext_cp_id);

			if ($ext_cp instanceof CustomProperty) {
				// build temporary table assigining member custom property values to tasks
				// to make the query faster
				
				// create temp table
				$tmp_cpval_table_name = TABLE_PREFIX. "tmp_cpval_table_" . logged_user()->getId();
				$temp_table_columns = array("object_id int", "value varchar(255)", "custom_property_id int");
				$temp_table_columns_sql = implode(", ", $temp_table_columns);
				DB::execute("DROP TABLE IF EXISTS $tmp_cpval_table_name;");
				DB::execute("CREATE TABLE IF NOT EXISTS $tmp_cpval_table_name ($temp_table_columns_sql) ENGINE=MEMORY;");
				DB::execute("TRUNCATE TABLE $tmp_cpval_table_name;");
	
				// insert data into tmp table
				$sql = "
					INSERT INTO $tmp_cpval_table_name (object_id, value, custom_property_id)
						SELECT t.object_id, COALESCE(v.value, ''), ".$cp->getId()."
						FROM ".TABLE_PREFIX."project_tasks t
						LEFT JOIN ".TABLE_PREFIX."custom_property_values v
						ON v.object_id = (
							SELECT mm.object_id FROM ".TABLE_PREFIX."members mm
							INNER JOIN ".TABLE_PREFIX."object_members omm ON omm.member_id = mm.id AND omm.object_id = t.object_id
							WHERE mm.object_type_id = '$ext_ot_id' 
							LIMIT 1
						)
						AND v.custom_property_id = '$ext_cp_id';
				";
				DB::execute($sql);

				// update cp type so we can use the same code to get the group names
				$cp->setType($ext_cp->getType());

				// update join table, use the temp table
				$join_table_name = $tmp_cpval_table_name;

			}
		}

		// set up join params for the queries
		$join_params = array();
		$join_params['join_type'] = "LEFT ";
		$join_params['table'] = $join_table_name;
		$join_params['jt_field'] = "object_id";
		$join_params['e_field'] = "object_id";

		// boolean CP uses string group IDs ('yes', 'no', 'unassigned') to avoid
		// negative integers being mangled by the clean_group_id regex further below
		$boolean_group_id_to_value = array('yes' => 1, 'no' => -1, 'unassigned' => 0);

		// this condition is used when we want show more task for a cp group (also consider using clean group id)
		if (!is_null($groupId)) {
			if ($cp->getType() == 'boolean') {
				$boolean_numeric = array_key_exists($groupId, $boolean_group_id_to_value) ? $boolean_group_id_to_value[$groupId] : 0;
				$join_params['on_extra'] = " AND `jt`.`value` = $boolean_numeric";
			} else {
				$join_params['on_extra'] = " AND (`jt`.`value` = '$groupId' OR REGEXP_REPLACE(jt.value, '[^a-zA-Z0-9]', '')  = '$groupId')";
			}
		}

		$group_id_column = "COALESCE(`jt`.`value`, '') AS group_id ";
		$group_name_column = "`jt`.`value` AS group_name";
		if ($cp->getType() == 'boolean') {

			$group_id_column = "IF(`jt`.`value` = 1, 'yes', IF(`jt`.`value` = -1, 'no', 'unassigned')) AS group_id ";
			$group_name_column = "IF (`jt`.`value` = 1, '".lang('yes')."', IF(`jt`.`value` = -1, '".lang('no')."', '".lang('unassigned')."')) AS group_name";
			
		} else if (in_array($cp->getType(), ['contact', 'user', 'object_link'])) {
			$group_id_column = "IF (`jt`.`value` = 0, '', COALESCE(`jt`.`value`, '')) AS group_id ";
			$group_name_column = "`cpo_name`.`name` AS group_name";
			if (!isset($join_params['on_extra'])) {
				$join_params['on_extra'] = "";
			}
			$join_params['on_extra'] .= " LEFT JOIN `" . TABLE_PREFIX . "objects` `cpo_name` ON `cpo_name`.`id` = `jt`.`value`";
		}

		$select_columns = array(
			$group_id_column,
			$group_name_column,
			"COUNT(`e`.`object_id`) AS total"
		);

		// initialize variables to prevent warnings/errors in the log
		$groups_to_return = array();
		
		$groups = ProjectTasks::instance()->listing(array(
			"sql_before_columns" => 'DISTINCT ',
			"select_columns" => $select_columns,
			"extra_conditions" => $conditions . $list_subtasks_cond . " AND `jt`.`custom_property_id` = " . $cp->getId(),
			"group_by" => " `jt`.`value`",
			"order" => " `group_name`",
			"order_dir" => " ASC",
			"join_params" => $join_params,
			"count_results" => false,
			"fire_additional_data_hook" => false,
			"raw_data" => true,
		))->objects;
		
		if (!$groups) $groups = array();
        $total_groups = count($groups);

		// move to offset
		if ($groups_count > 0) {
			$groups = array_slice($groups, $groups_offset, count($groups));
		}
		$groups_to_return = array();

		foreach ($groups as $key => $group) {
			// get the clean group id so we can use it to compare
			$clean_group_id = preg_replace('/[^a-zA-Z0-9]/', '', $groups[$key]['group_id']);

			if (!is_null($groupId) && $group['group_id'] != $groupId && $clean_group_id != $groupId) {
				continue;
			}

			if ($cp->getType() == 'boolean') {
				$boolean_numeric = array_key_exists($group['group_id'], $boolean_group_id_to_value) ? $boolean_group_id_to_value[$group['group_id']] : 0;
				$group_conditions = " AND `jt`.`custom_property_id` = " . $cp->getId() . " AND `jt`.`value` = " . $boolean_numeric . " ";
			} else {
				$group_conditions = " AND `jt`.`custom_property_id` = " . $cp->getId() . " AND `jt`.`value` = " . DB::escape($group['group_id']) . " ";
			}
			if (!$only_totals) {
				$tasks_in_group = $this->getTasksInGroup($conditions . $group_conditions . $list_subtasks_cond, $start, $limit, $join_params);
				$groups[$key]['root_total'] = $tasks_in_group['total_roots_tasks'];
				$groups[$key]['group_tasks'] = $tasks_in_group['tasks'];
			}
			
			$group_conditions = str_replace("`jt`", "`cpval`", $group_conditions);
			$join_on_extra = "
				LEFT JOIN `" . $join_table_name ."` `cpval`
				ON `e`.`object_id` = `cpval`.`object_id`
			";
			$totals = $this->getGroupTotals($conditions . $group_conditions, $join_on_extra);

			foreach ($totals as $total_key => $total) {
				$groups[$key][$total_key] = $total;
			}

			$groups[$key]['group_icon'] = "ico-color0";
			if ($groups[$key]['group_id'] == '' && $groups[$key]['group_name'] == '') {
				$groups[$key]['group_name'] = lang('none');
			}

			// assign clean group id to prevent issues in frontend
			$groups[$key]['group_id'] = $clean_group_id;
			
			$groups_to_return[] = $groups[$key];
			
			if (count($groups_to_return) >= $groups_count) {
				return $groups_to_return;
			}
		}

		// cleanup tmp table if needed
		if (isset($tmp_cpval_table_name) && $tmp_cpval_table_name != '') {
			DB::execute("DROP TABLE IF EXISTS $tmp_cpval_table_name;");
		}

		if ($cp->getType() == 'boolean') {
			$boolean_group_order = array('yes' => 0, 'no' => 1, 'unassigned' => 2);
			usort($groups_to_return, function($a, $b) use ($boolean_group_order) {
				$oa = isset($boolean_group_order[$a['group_id']]) ? $boolean_group_order[$a['group_id']] : 3;
				$ob = isset($boolean_group_order[$b['group_id']]) ? $boolean_group_order[$b['group_id']] : 3;
				return $oa - $ob;
			});
		}

		return $groups_to_return;
	}


    private function getDimensionGroups($dim_id, $member_type_id, $conditions, $show_more_conditions, $list_subtasks_cond, $only_totals = false, &$groups_offset = 0, $groups_count = 0, &$total_groups = 0) {
		if (!isset($show_more_conditions)) $show_more_conditions = array();
        $groupId = array_var($show_more_conditions, 'groupId');
        $start   = array_var($show_more_conditions, 'start', 0);
        $limit   = array_var($show_more_conditions, 'limit', user_config_option('noOfTasks'));

		$join_params = array();
        $join_params['join_type'] = "INNER ";
        $join_params['table'] = TABLE_PREFIX . "object_members";
        $join_params['jt_field'] = "object_id";
        $join_params['e_field'] = "object_id";

        //this condition is used when we want show more task for a member
        $member_more_cond = "";
        if (!is_null($groupId) && $groupId > 0) {
            $member_more_cond = " AND  `jt`.`member_id` = $groupId";
        }

        // is_optimization=0 on jt means: direct member assignment (deepest level), not a parent optimization record.
        // This replaces the former NOT EXISTS / MAX(depth) subquery with a simple indexed column filter.
        $join_params['on_extra'] = " INNER  JOIN `" . TABLE_PREFIX . "members` `jtm` ON `jt`.`member_id` = `jtm`.`id` AND `jt`.`is_optimization` = 0 AND `jtm`.`dimension_id` = $dim_id AND `jtm`.`object_type_id` = $member_type_id $member_more_cond ";

		// initialize variables to prevent warnings/errors in the log
		$groups_to_return = array();
		$total_groups = 0;

        if (is_null($groupId) || $groupId > 0) {
            $groups = ProjectTasks::instance()->listing(array(
                        "sql_before_columns" => 'DISTINCT ',
                        "select_columns" => array("`jtm`.`id` AS group_id ", "`jtm`.`parent_member_id` AS group_parent ", "`jtm`.`display_name` AS group_name ", "`jtm`.`object_type_id` AS group_parent_type_id ", "`jtm`.`color` AS group_icon ", "COUNT(`e`.`object_id`) AS total"),
                        "extra_conditions" => $conditions . $list_subtasks_cond,
                        "group_by" => " `jtm`.`id`",
                        "order" => " `jtm`.`display_name`",
                        "order_dir" => " ASC",
                        "join_params" => $join_params,
                        "count_results" => false,
						"fire_additional_data_hook" => false,
                        "raw_data" => true,
                    ))->objects;

			if (!$groups) $groups = array();
            $total_groups = count($groups);
			// move to offset
			if ($groups_count > 0) {
				$groups = array_slice($groups, $groups_offset, count($groups));
			}
			$groups_to_return = array();
			
            foreach ($groups as $key => $group) {
                if (!is_null($groupId) && $group['group_id'] != $groupId) {
                    continue;
                }


                $group_conditions = " AND `jtm`.`id` = " . $group['group_id'];
                if (!$only_totals) {
	                $tasks_in_group = $this->getTasksInGroup($conditions . $group_conditions . $list_subtasks_cond, $start, $limit, $join_params);
	                $groups[$key]['root_total'] = $tasks_in_group['total_roots_tasks'];
	                $groups[$key]['group_tasks'] = $tasks_in_group['tasks'];
                }
                
                // is_optimization=0 on jtom means: direct member assignment (deepest level), not a parent optimization record.
                $join_on_extra = " INNER  JOIN `" . TABLE_PREFIX . "object_members` `jtom` ON `e`.`object_id` = `jtom`.`object_id` AND `jtom`.`is_optimization` = 0 ";
                $join_on_extra .= " INNER  JOIN `" . TABLE_PREFIX . "members` `jtm` ON `jtom`.`member_id` = `jtm`.`id` AND `jtm`.`dimension_id` = $dim_id AND `jtm`.`object_type_id` = $member_type_id ";

                $totals = $this->getGroupTotals($conditions . $group_conditions, $join_on_extra);

                foreach ($totals as $total_key => $total) {
                    $groups[$key][$total_key] = $total;
                }

                $groups[$key]['group_icon'] = "ico-color" . $group['group_icon'];

                //breadcrumb
                if ($group['group_parent']) {
                    $groups[$key]['group_memPath'] = json_encode(array($dim_id => array($group['group_parent_type_id'] => array($group['group_parent']))));
                }
                
                $groups_to_return[] = $groups[$key];
                
                if (count($groups_to_return) >= $groups_count) {
                	return $groups_to_return;
                }
            }
        }
        
        if ($groups_offset > $total_groups) {
	        // this means that the unknown group has already been loaded
        	return $groups_to_return;
        }

        //START unknown group
        if (is_null($groupId) || $groupId == 0) {
            $unknown_group['group_id'] = 0;
            $member_type = ObjectTypes::instance()->findById($member_type_id);
            $unknown_group['group_name'] = lang('without a member') . " " . $member_type->getObjectTypeName();

            $conditions .= " AND NOT EXISTS (
 										SELECT my.id FROM " . TABLE_PREFIX . "members my
 										INNER JOIN " . TABLE_PREFIX . "object_members tom ON my.id=tom.member_id
										WHERE my.dimension_id='$dim_id' AND my.object_type_id='$member_type_id' AND tom.object_id=o.id
			)";

            $tasks_in_group = $this->getTasksInGroup($conditions . $list_subtasks_cond, $start, $limit, '');

            $unknown_group['root_total'] = $tasks_in_group['total_roots_tasks'];
            $unknown_group['group_tasks'] = $tasks_in_group['tasks'];

            $unknown_group_totals = ProjectTasks::instance()->listing(array(
                        "select_columns" => array("time_estimate"),
                        "extra_conditions" => $conditions,
                        "join_params" => $join_params,
                        "count_results" => false,
                        "raw_data" => true,
						"fire_additional_data_hook" => false,
                        "query_wraper_start" => "SELECT count(*)  AS total  , SUM(time_estimate) AS group_time_estimate FROM (",
                        "query_wraper_end" => " ) AS temporal ",
                    ))->objects;

            $unknown_group['total'] = $unknown_group_totals[0]['total'];
            $unknown_group['group_time_estimate'] = $unknown_group_totals[0]['group_time_estimate'];
            $unknown_group['estimatedTime'] = str_replace(',', ',<br>', DateTimeValue::FormatTimeDiff(new DateTimeValue(0), new DateTimeValue($unknown_group['group_time_estimate'] * 60), 'hm', 60));
            if (count($unknown_group['group_tasks']) > 0) {
                $groups_to_return[] = $unknown_group;
				$total_groups += 1;
            }
        }
        //END unknown group

        return $groups_to_return;
    }

    private function getNothingGroups($conditions, $show_more_conditions, $list_subtasks_cond, $only_totals = false, &$groups_offset = 0, $groups_count = 0, &$total_groups = 0) {
        if (!isset($show_more_conditions)) $show_more_conditions = array();
        $groupId = array_var($show_more_conditions, 'groupId');
        $start   = array_var($show_more_conditions, 'start', 0);
        $limit   = array_var($show_more_conditions, 'limit', user_config_option('noOfTasks'));

        
        $total_groups = 1;
        if ($groups_offset < 1) {
        	$groups_offset += $groups_count;
        } else {
        	// dont reload the groups if already loaded
        	return array();
        }

        $groups = ProjectTasks::instance()->listing(array(
                    "sql_before_columns" => 'DISTINCT ',
                    "select_columns" => array("COUNT(o.id) AS total"),
                    "extra_conditions" => $conditions . $list_subtasks_cond,
                    "count_results" => false,
					"fire_additional_data_hook" => false,
                    "raw_data" => true,
                ))->objects;

        //$more_group_ret = array();
        foreach ($groups as $key => $group) {
        	if (!$only_totals) {
        	    $tasks_in_group = $this->getTasksInGroup($conditions . $list_subtasks_cond, $start, $limit);
	            //$tasks_in_group = $this->getTasksInGroup($conditions . $group_conditions . $list_subtasks_cond, $start, $limit);
	
	            if (count($tasks_in_group['tasks']) <= 0) {
	                $groups = array();
					$total_groups = 0;
	                continue;
	            }
        	}else{
                // *** LC 2023-10-03
                $tasks_in_group = array( 
                    'total_roots_tasks' => 0,
                    'tasks' => array(),
				);
                // end
            }

            $group_conditions = "";
            $groups[$key]['group_id'] = "nothing";
            $groups[$key]['group_name'] = lang('tasks');
            $groups[$key]['group_icon'] = 'icon-list-todo';

            // Only set root_total/group_tasks on full loads, mirroring the other group
            // builders. On only_totals requests these must be left untouched: the dummy
            // branch above yields total_roots_tasks = 0, and updateTaskGroups() would merge
            // that 0 over the client's real root_total, making showMore (total_tasks_loaded <
            // root_total) false and dropping the "show more"/"show all" links on the cache
            // return path.
            if (!$only_totals) {
                $groups[$key]['root_total'] = $tasks_in_group['total_roots_tasks'];
                $groups[$key]['group_tasks'] = $tasks_in_group['tasks'];
            }

            //group totals
            $totals = $this->getGroupTotals($conditions . $group_conditions);
            foreach ($totals as $total_key => $total) {
                $groups[$key][$total_key] = $total;
            }
        }
        return $groups;
    }

    private function getTasksInGroup($conditions, $start, $limit, $join_params = null, $group_by = null) {
        $this->getListingOrderBy($order, $order_dir);
        $subtasks_extra_conditions = $this->getSubtasksStatusExtraConditions();

        //START tasks tree
        $list_subtasks = user_config_option('tasksShowSubtasksStructure') && !user_config_option('show_tasks_list_as_gantt');
        if ($list_subtasks) {
            // get the sql that brings all the root tasks ids

            $listing_sql = ProjectTasks::instance()->listing(array(
                "select_columns" => array("*"),
                "extra_conditions" => $conditions . " AND e2.object_id IN (e.parents_path) ",
                "join_params" => $join_params,
                "group_by" => $group_by,
                "count_results" => false,
				"fire_additional_data_hook" => false,
                "raw_data" => true,
                "only_return_query_string" => true,
            ));

            // generate the sql that appends to the general conditions the part to exclude the tasks that 
            // have their parent in the current group with the same conditions
            $sub_listing_sql = str_replace(array("`e`.", "e."), "e2.", $listing_sql);
            $sub_listing_sql = str_replace("project_tasks e", "project_tasks e2", $sub_listing_sql);
			
			/* these 2 lines have been commented because this is not necessary, as they are in a subquery, and sometimes were the provoking a bug
            $sub_listing_sql = str_replace(array("`om`.", "om."), "om2.", $sub_listing_sql);
            $sub_listing_sql = str_replace("object_members om", "object_members om2", $sub_listing_sql);
            $sub_listing_sql = str_replace("object_members tom", "object_members tom2", $sub_listing_sql);
            */

            $sub_listing_sql = str_replace("e2.parents_path", "e.parents_path", $sub_listing_sql);

            $conditions = $conditions . " AND NOT EXISTS($sub_listing_sql)";
        }
        //END tasks tree

        $original_order = $order;
        // when order is by assigned user => join with objects table and order by name
        if ($order == 'assigned_to_contact_id') {
            if (is_null($join_params) || empty($join_params)) {
                $join_params = array();
                $join_params['join_type'] = "LEFT ";
                $join_params['table'] = TABLE_PREFIX . "objects";
                $join_params['jt_field'] = "id";
                $join_params['e_field'] = "assigned_to_contact_id";

                $order = "jt.name";
            } else {
                $extra = " LEFT JOIN `" . TABLE_PREFIX . "objects` `c` ON `c`.`id` = `e`.`assigned_to_contact_id` ";

                if (isset($join_params['on_extra']))
                    $join_params['on_extra'] .= $extra;
                else
                    $join_params['on_extra'] = $extra;

                $order = "c.name";
            }
        }

		if (str_starts_with($order, "dim_")) {
			$exploded = explode("_", $order);
			$order_dim_id = $exploded[1];
			$order_ot_id = $exploded[2];

			if (empty($join_params)) {
				$join_params = array();
				$join_params['join_type'] = "LEFT ";
				$join_params['table'] = TABLE_PREFIX . "object_members";
				$join_params['jt_field'] = "object_id";
				$join_params['e_field'] = "object_id";
				$join_params['on_extra'] = " LEFT JOIN `" . TABLE_PREFIX . "members` `mem_order` ON `mem_order`.`id`=`jt`.`member_id` AND `mem_order`.`dimension_id` = $order_dim_id AND `mem_order`.`object_type_id` = $order_ot_id";
				
			} else {

				$extra = "
					LEFT JOIN `" . TABLE_PREFIX . "object_members` `om_ord` ON `om_ord`.`object_id` = `e`.`object_id` 
					LEFT JOIN `" . TABLE_PREFIX . "members` `mem_order` ON `mem_order`.`id`=`om_ord`.`member_id` AND mem_order.dimension_id = $order_dim_id AND mem_order.object_type_id = $order_ot_id
				";

				if (!isset($join_params['on_extra'])) {
					$join_params['on_extra'] = "";
				}
				$join_params['on_extra'] .= $extra;
			}

			$order = "mem_order.display_name";
		}
        
        $hook_order_result = null;
        Hook::fire("override_tasks_list_order_by", array('order' => $order, 'join_params' => $join_params), $hook_order_result);
        if (is_array($hook_order_result)) {
        	if ($hook_order_result['order']) {
        		$order = $hook_order_result['order'];
        		if ($hook_order_result['order_dir']) $order_dir = $hook_order_result['order_dir'];
        	}
        	if ($hook_order_result['join_params']) {
        		$join_params = $hook_order_result['join_params'];
        	}
        }
        
        // when ordering by priority, ensure that they are ordered by name too
        if (in_array($original_order, array('priority', 'assigned_to_contact_id'))) {
        	$order = array($order, array('col' => 'o.name', 'dir' => 'ASC'));
        }

        $tasks_listing = ProjectTasks::instance()->listing(array(
            "select_columns" => array("DISTINCT e.*", "o.*"),
            "extra_conditions" => $conditions,
            "join_params" => $join_params,
            "group_by" => $group_by,
            "start" => $start,
            "limit" => $limit,
            "order" => $order,
            "order_dir" => $order_dir,
            "count_results" => true,
			"fire_additional_data_hook" => false,
            "raw_data" => true,
        ));

        $tasks =  $tasks_listing->objects ? $tasks_listing->objects : array();
        $total_see_roots_tasks = $tasks_listing->total;

        // Pre-warm caches for all tasks in a single query each, eliminating N+1 patterns
        if (!empty($tasks)) {
            $all_task_ids = array_column($tasks, 'object_id');
            ObjectMembers::instance()->getCachedObjectMembers($all_task_ids[0], $all_task_ids);
            // The subtask-ids prefetch cache is keyed by parent id only (no extra conditions),
            // so it can only be used when we are NOT filtering subtasks by status. When the
            // "show subtasks outside status filter" preference is off and a status filter is
            // active, each getSubTasksIds($extra) bypasses the cache and runs its own query
            // (N+1). Acceptable trade-off: it is opt-in and only affects filtered views.
            if ($subtasks_extra_conditions === '') {
                ProjectTasks::prefetchSubtaskIds($all_task_ids);
            }
            ProjectTasks::prefetchMembersForListing($all_task_ids);
            CustomPropertyValues::prefetchForObjects($all_task_ids);
        }

        $task_ids = array();
        $tasks_array = array();

        foreach ($tasks as $task) {
            if (isset($this->is_exporting) && $this->is_exporting) {
				// Lean export-only hydrator: same row shape getArrayInfo produces for
				// the spreadsheet but skips raw_value / can_add_timeslots / dependencies
				// / open_timeslots / description sanitization that the export never reads.
				$tasks_array[] = ProjectTasks::getArrayInfoForExport($task);
			} else if ($this->is_listing_for_gantt) {
				$tasks_array[] = ProjectTasks::getArrayInfoForGantt($task, $subtasks_extra_conditions);
			} else if (Plugins::instance()->isActivePlugin('advanced_billing')) {
				$full = true;
				$include_members_data = true;
				$tasks_array[] = ProjectTasks::getArrayInfo($task, $full, $include_members_data, true, true, true, false, $subtasks_extra_conditions);
			} else {
				// Description is never rendered in the task listing — skip it to reduce payload size
				$tasks_array[] = ProjectTasks::getArrayInfo($task, false, false, true, true, true, false, $subtasks_extra_conditions);
			}
            $task_ids[] = $task['object_id'];
        }
        $read_objects = ReadObjects::getReadByObjectList($task_ids, logged_user()->getId());
        foreach ($tasks_array as &$data) {
            $data['isread'] = isset($read_objects[$data['id']]);
        }

        $return_array = array();
        $return_array['total_roots_tasks'] = $total_see_roots_tasks;
        $return_array['tasks'] = $tasks_array;
        return $return_array;
    }

    private function getRootNodes(array $dataset_see) {
        $root_nodes_ids = array();

        $ids_array = array();
        foreach ($dataset_see as $node) {
            $ids_array[] = $node['object_id'];
        }

        foreach ($dataset_see as $node) {
            //is root 
            if ($node['parent_id'] == 0) {
                $root_nodes_ids[] = $node['object_id'];
                continue;
            }

            //check if there's an ancestor
            $is_root = true;
            $parents_ids = explode(",", $node['parents_path']);
            foreach ($parents_ids as $parent_id) {
                if (in_array($parent_id, $ids_array)) {
                    $is_root = false;
                    continue;
                }
            }
            if ($is_root) {
                $root_nodes_ids[] = $node['object_id'];
            }
        }

        return $root_nodes_ids;
    }

    /**
     * Group-by value this install can actually use.
     *
     * A saved group-by can name a dimension or member type that is not present here, for example
     * when the default was seeded from a package with more plugins enabled. The client builds its
     * group-by list from what this install has, so such a value matches no entry in the selector
     * and cannot be grouped by either. Report it as no grouping, so the list and the selector agree.
     *
     * @param string $groupBy
     * @return string
     */
    private function resolveGroupBy($groupBy) {
        if (substr($groupBy, 0, 16) !== "dimmembertypeid_") {
            return $groupBy;
        }

        $dim_arr = explode("_", substr($groupBy, 16));
        $dimension = Dimensions::instance()->findById((int) array_var($dim_arr, 0, 0));
        $member_type = ObjectTypes::instance()->findById((int) array_var($dim_arr, 1, 0));

        if (!($dimension instanceof Dimension) || !($member_type instanceof ObjectType)) {
            return 'nothing';
        }

        return $groupBy;
    }

    private function getGroups($groupBy, $conditions, $show_more_conditions, $include_empty_milestones = true, $only_totals = false, &$groups_offset = 0, $groups_count = 0, &$total_groups = 0) {
        $groups = array();

        $groupBy = $this->resolveGroupBy($groupBy);

        $group_by_date = array('due_date', 'start_date', 'created_on', 'completed_on');
        $group_by_priority = array('priority');
        $group_by_user = array('assigned_to', 'created_by', 'completed_by');
        $group_by_status = array('status');
        $group_by_nothing = array('nothing');
        $group_by_milestone = array('milestone');

        $list_subtasks_cond = "";

        //Group by date
        if (in_array($groupBy, $group_by_date)) {
            $groups = $this->getDateGroups($groupBy, $conditions, $show_more_conditions, $list_subtasks_cond, $only_totals, $groups_offset, $groups_count, $total_groups);
            //Group by priority
        } elseif (in_array($groupBy, $group_by_priority)) {
            $groups = $this->getPriorityGroups($conditions, $show_more_conditions, $list_subtasks_cond, $only_totals, $groups_offset, $groups_count, $total_groups);
            //Group by users
        } elseif (in_array($groupBy, $group_by_user)) {
            $groups = $this->getUsersGroups($groupBy, $conditions, $show_more_conditions, $list_subtasks_cond, $only_totals, $groups_offset, $groups_count, $total_groups);
            //Group by status
        } elseif (in_array($groupBy, $group_by_status)) {
            $groups = $this->getStatusGroups($conditions, $show_more_conditions, $list_subtasks_cond, $only_totals, $groups_offset, $groups_count, $total_groups);
            //Group by milestone
        } elseif (in_array($groupBy, $group_by_milestone)) {
            $groups = $this->getMilestoneGroups($conditions, $show_more_conditions, $list_subtasks_cond, $include_empty_milestones, $only_totals, $groups_offset, $groups_count, $total_groups);
            //Group by nothing
        } elseif (in_array($groupBy, $group_by_nothing)) {
            $groups = $this->getNothingGroups($conditions, $show_more_conditions, $list_subtasks_cond, $only_totals, $groups_offset, $groups_count, $total_groups);
            //Group by dimension
        } elseif (substr($groupBy, 0, 16) === "dimmembertypeid_") {
            $dim_str = substr($groupBy, 16);
            $dim_arr = explode("_", $dim_str);

            $dim_id = (int) array_var($dim_arr, 0, 0);
            $member_type_id = (int) array_var($dim_arr, 1, 0);

            //If Group by folder check context in order to decide which folder type use
            //Remove this part when the folders are all the same
            $otf = ObjectTypes::findByName('folder');
            if ($otf instanceof ObjectType && $otf->getId() == $member_type_id) {
                $acontext = active_context();

                $ot_customer = ObjectTypes::findByName('customer');
                $ot_customer_id = $ot_customer instanceof ObjectType ? $ot_customer->getId() : -1;

                $ot_project = ObjectTypes::findByName('project');
                $ot_project_id = $ot_project instanceof ObjectType ? $ot_project->getId() : -1;

                foreach ($acontext as $scontext) {
                    if ($scontext instanceof Member) {
                        $scontext_ot = $scontext->getObjectTypeId();
                        if ($scontext_ot == $ot_project_id) {
                            $ot_project_folder = ObjectTypes::findByName('project_folder');
                            if ($ot_project_folder instanceof ObjectType) $member_type_id = $ot_project_folder->getId();
                        }
                        if ($scontext_ot == $ot_customer_id) {
                            $ot_customer_folder = ObjectTypes::findByName('customer_folder');
                            if ($ot_customer_folder instanceof ObjectType) $member_type_id = $ot_customer_folder->getId();
                        }
                    }
                }
            }

            $groups = $this->getDimensionGroups($dim_id, $member_type_id, $conditions, $show_more_conditions, $list_subtasks_cond, $only_totals, $groups_offset, $groups_count, $total_groups);

		} elseif (str_starts_with($groupBy, "cp_")) {

			$cp_id = str_replace("cp_", "", $groupBy);
			$cp = CustomProperties::getCustomProperty($cp_id);

			if ($cp instanceof CustomProperty) {

				$groups = $this->getCustomPropertyGroups($cp, $conditions, $show_more_conditions, $list_subtasks_cond, $only_totals, $groups_offset, $groups_count, $total_groups);

			}
		}

        return $groups;
    }

    //Return the groups where the task belongs to
    function get_groups_for_task() {
        ajx_current("empty");
        $task_id = array_var($_REQUEST, 'taskId', 0);
        $conditions = " AND `e`.`object_id` = $task_id";
        $groupBy = user_config_option('tasksGroupBy');
        $groups = $this->getGroups($groupBy, $conditions, null, false);

        if (is_null($groups)) {
            $groups = array();
        }
        $data['taskId'] = $task_id;
        $data['groups'] = $groups;
        ajx_extra_data($data);
    }

    //TASK GROUP HELPER END

    function get_tasks_groups_list() {
        ajx_current("empty");
        $data = array();
        $this->is_listing_for_gantt = (bool) array_var($_REQUEST, 'for_gantt');
        $request_conditions = $this->get_tasks_request_conditions();
        $conditions = $request_conditions['conditions'];

        $groupId = array_var($_REQUEST, 'groupId', null);
        $start = array_var($_REQUEST, 'start', 0);
        $limit = array_var($_REQUEST, 'limit', user_config_option('noOfTasks'));
		// Prevent performance issues
		if ($limit > 500) {
			$limit = 500;
		}
        $show_more_conditions = array("groupId" => $groupId, "start" => $start, "limit" => $limit);
        $only_totals = array_var($_REQUEST, 'only_totals');
        $groups_offset = array_var($_REQUEST, 'groups_offset');
        $groups_count = array_var($_REQUEST, 'groups_count');
        // load all groups data when requesting only totals
        if ($only_totals) {
        	$groups_offset = 0;
        	$groups_count = 1000;
        }

        //Groups
        $groupBy = array_var($_REQUEST, 'tasksGroupBy', user_config_option('tasksGroupBy'));

        if (array_var($_REQUEST, 'tasksOrderBy', false)) {
            set_user_config_option('tasksOrderBy', array_var($_REQUEST, 'tasksOrderBy'), logged_user()->getId());
        }

        $total_groups = 0;
        $groups = $this->getGroups($groupBy, $conditions, $show_more_conditions, true, $only_totals, $groups_offset, $groups_count, $total_groups);
        if (is_null($groups)) {
            $groups = array();
        }
        $data['groups'] = $groups;
        $data['new_groups_offset'] = $groups_offset;
        $data['total_groups_count'] = (int) $total_groups;
        ajx_extra_data($data);
    }

    private function getListingOrderBy(&$order_by, &$order_dir) {
        if ($this->_cached_order_by !== null) {
            $order_by = $this->_cached_order_by;
            $order_dir = $this->_cached_order_dir;
            return;
        }
        $order_by = user_config_option('tasksOrderBy');
        $order_dir = user_config_option('tasksListingOrder');
        switch ($order_by) {
            case 'name':
                break;
            case 'assigned_to':
                $order_by = 'assigned_to_contact_id';
                break;
            case 'created_on':
            case 'due_date':
            case 'start_date':
            case 'completed_on':
                $order_by = "($order_by='0000-00-00 00:00:00'), $order_by";
                break;
        }
        $this->_cached_order_by = $order_by;
        $this->_cached_order_dir = $order_dir;
    }

    function get_tasks() {
        ajx_current("empty");
        $data = array();
        $tasks_array = array();

        $tasks_ids = array_map('intval', json_decode(array_var($_REQUEST, 'tasks_ids', null)));
        if (is_array($tasks_ids)) {
            $conditions = " AND e.`object_id` IN (" . implode(',', $tasks_ids) . ")";
            if ($this->shouldFilterSubtasksByStatus()) {
                $conditions .= $this->getTaskStatusConditionSql((int) user_config_option('task panel status', 2));
            }

            $this->getListingOrderBy($order_by, $order_dir);

            $join_params = null;
            if (str_starts_with($order_by, "dim_")) {
                $exploded = explode("_", $order_by);
                $order_dim_id = $exploded[1];
                $order_ot_id = $exploded[2];

                $join_params = array();
                $join_params['join_type'] = "LEFT ";
                $join_params['table'] = TABLE_PREFIX . "object_members";
                $join_params['jt_field'] = "object_id";
                $join_params['e_field'] = "object_id";
                $join_params['on_extra'] = " LEFT JOIN `" . TABLE_PREFIX . "members` `mem_order` ON `mem_order`.`id`=`jt`.`member_id` AND `mem_order`.`dimension_id` = $order_dim_id AND `mem_order`.`object_type_id` = $order_ot_id";

                $order_by = "mem_order.display_name";
            }

			// add second order criteria by name for cases when records are tied
			$order_by = array($order_by, array('col' => 'o.name', 'dir' => 'ASC'));

            $hook_order_result = null;
            Hook::fire("override_tasks_list_order_by", array('order' => $order_by, 'join_params' => $join_params), $hook_order_result);
            if (is_array($hook_order_result)) {
            	if ($hook_order_result['order']) {
            		$order_by = $hook_order_result['order'];
            		if ($hook_order_result['order_dir']) $order_dir = $hook_order_result['order_dir'];
            	}
            	if ($hook_order_result['join_params']) {
            		$join_params = $hook_order_result['join_params'];
            	}
            }

            $tasks = ProjectTasks::instance()->listing(array(
            			"select_columns" => array("e.*", "o.*"),
                        "extra_conditions" => $conditions,
                        "count_results" => false,
						"fire_additional_data_hook" => false,
                        "order" => $order_by,
                        "order_dir" => $order_dir,
            			"join_params" => $join_params,
                        "raw_data" => true,
                    ))->objects;

            $tasks_array = array();
            // Compute once outside the loop: for status 21 (subscribed) this runs a DB query,
            // and the result is identical for every task in the request.
            $subtasks_extra_conditions = $this->getSubtasksStatusExtraConditions();
            foreach ($tasks as $task) {
            	// Description is never rendered in the task listing — skip it to reduce payload size
				$tasks_array[] = ProjectTasks::getArrayInfo($task, false, false, true, true, true, false, $subtasks_extra_conditions);
            }
        }

        $data['tasks'] = $tasks_array;
        ajx_extra_data($data);
    }

    function users_for_tasks_list_filter() {
        ajx_current("empty");
        // Get Users Info
        if (logged_user()->isGuest()) {
            $users = array(logged_user());
        } else {
            $include_inactive = config_option('show_inactive_users_on_filters');
            $users = allowed_users_to_assign(null, true, false, true, null, $include_inactive);
        }

        $users_data = array();
        $user_ids = array(-1);
        foreach ($users as $user) {
            $user_ids[] = $user->getId();
            $users_data[] = $user->getArrayInfo();
        }

        // only companies with users
        $companies = Contacts::instance()->findAll(array(
                    "conditions" => "e.is_company = 1",
                    "join" => array(
                        "table" => Contacts::instance()->getTableName(),
                        "jt_field" => "object_id",
                        "j_sub_q" => "SELECT xx.object_id FROM " . Contacts::instance()->getTableName(true) . " xx WHERE
				xx.is_company=0 AND xx.company_id = e.object_id AND xx.object_id IN (" . implode(",", $user_ids) . ") LIMIT 1"
                    )
        ));

        $companies_data = array();
        foreach ($companies as $comp) {
            $companies_data[] = $comp->getArrayInfo();
        }

        ajx_extra_data(array('companies' => $companies_data, 'users' => $users_data));
    }

    function new_list_tasks() {
        //load config options into cache for better performance
        load_user_config_options_by_category_name('task panel');

		// initialize task list user preferences for group by and order allowed columns
		ProjectTasks::instance()->initTaskListUserPreferences();

        $isJson = array_var($_GET, 'isJson', false);
        if ($isJson)
            ajx_current("empty");

        $request_conditions = $this->get_tasks_request_conditions();
        $conditions = $request_conditions['conditions'];
        $filter_value = $request_conditions['filterValue'];
        $filter = $request_conditions['filter'];
        $status = $request_conditions['status'];

        $tasks = array();

        $pendingstr = $status == 0 ? " AND `e`.`completed_on` = " . DB::escape(EMPTY_DATETIME) . " " : "";
        $milestone_conditions = " AND `is_template` = false " . $pendingstr;

        //Find all internal milestones for these tasks
        $internalMilestones = ProjectMilestones::instance()->listing(array("extra_conditions" => $milestone_conditions))->objects;

        //Find all external milestones for these tasks, external milestones are the ones that belong to a parent member and have tasks in the current member
        $milestone_ids = array();
        $task_ids = array();
        if ($tasks) {
            foreach ($tasks as $task) {
                $task_ids[] = $task['id'];
                if ($task['milestone_id'] != 0) {
                    $milestone_ids[$task['milestone_id']] = $task['milestone_id'];
                }
            }

            // generate request cache
            ObjectMembers::instance()->getCachedObjectMembers(0, $task_ids);
            ProjectTasks::instance()->findByRelatedCached(0, $task_ids);
        }


        // custom properties options, check if there is a config option to show each cp, if not then create it
        Env::useHelper('inline_cp_edit');
        $cps_definition = array();
        $task_ot_id = ProjectTasks::instance()->getObjectTypeId();

        $cps = CustomProperties::getAllCustomPropertiesByObjectType($task_ot_id);
        // The `object_subtype_id` column only exists on CustomProperty when the
        // object_subtypes plugin is active (it is injected via the object_definition
        // hook). Resolve once so the per-CP loop can emit it safely.
        $object_subtypes_active = Plugins::instance()->isActivePlugin('object_subtypes');
        foreach ($cps as $cp) {/* @var $cp CustomProperty */
            $inline_permission = inline_cp_get_permission($cp->getId(), $task_ot_id);
            $is_calculated = method_exists($cp, 'getIsCalculated') && $cp->getIsCalculated();
            $is_editable = !method_exists($cp, 'getIsEditable') || $cp->getIsEditable();
            // display_member_property is editable inline when the CP is marked as
            // editable (it stores an override on the task object).
            $is_display_member_prop = ($cp->getType() == 'display_member_property');
            $can_inline_edit = !$cp->getIsDisabled()
                && (!$is_display_member_prop || $is_editable)
                && (!$is_calculated || $is_editable)
                && $inline_permission['is_in_form']
                && $inline_permission['can_edit'];
            $cp_data = array(
                'id' => $cp->getId(),
                'code' => $cp->getCode(),
                'name' => clean($cp->getName()),
                'show_in_lists' => $cp->getShowInLists(),
                'type' => $cp->getType(),
                'is_required' => (bool) $cp->getIsRequired(),
                'is_multiple_values' => (bool) $cp->getIsMultipleValues(),
                'is_calculated' => (bool) $is_calculated,
                'is_editable' => (bool) $is_editable,
                // Only CPs that belong to a property group for tasks are inline-editable.
                // When the advanced_core plugin is absent, default to true (allow editing).
                'is_in_form' => $inline_permission['is_in_form'],
                'can_inline_edit' => (bool) $can_inline_edit,
                // Subtype this CP belongs to: 0 = common (every subtype), N = only
                // tasks of subtype N. Mirrors the task form filter
                // `object_subtype_id IN (0, <task subtype>)` so the inline editor can
                // hide CPs that don't exist for a given row's subtype. 0 when the
                // object_subtypes plugin is off (no subtypes → no restriction).
                'object_subtype_id' => $object_subtypes_active ? (int) $cp->getColumnValue('object_subtype_id') : 0,
                // Configured decimal precision for numeric/amount CPs; drives the
                // number input's `step` in the inline editor. null when unset.
                'decimal_digits' => $cp->getColumnValue('decimal_digits'),
            );

            // For 'display_member_property' CPs with edition allowed, resolve the referenced
            // member CP so the inline editor can pick the correct input type (boolean → select,
            // date → date picker, etc.) and show the same propagation warning the normal task
            // form shows.
            if ($is_display_member_prop && $is_editable && function_exists('mfio_resolve_external_cp')) {
                $resolved = mfio_resolve_external_cp($cp);
                if ($resolved) {
                    $ext_cp     = $resolved['ext_cp'];
                    $mem_type   = ObjectTypes::instance()->findById($resolved['mem_type_id']);
                    $obj_type   = ObjectTypes::instance()->findById($task_ot_id);
                    $mem_name   = $mem_type ? $mem_type->getObjectTypeName() : '';
                    $obj_name   = $obj_type ? $obj_type->getObjectTypeName() : '';
                    $cp_data['resolved_type']               = $ext_cp->getType();
                    $cp_data['resolved_values']             = $ext_cp->getValues();
                    $cp_data['resolved_is_multiple_values'] = (bool) $ext_cp->getIsMultipleValues();
                    $cp_data['resolved_member_type_name']   = $mem_name;
                    $cp_data['resolved_object_type_name']   = $obj_name;
                    $cp_data['warning_msg'] = lang(
                        'editing this value in this objtype will update the main value at the memtype level',
                        $obj_name, $mem_name
                    );
                }
            }

            $config_option_name = 'tasksShowCP_' . $cp->getId();
            $conf_opt = ContactConfigOptions::getByName($config_option_name);
            if (is_null($conf_opt)) {
                $conf_opt = new ContactConfigOption();
                $conf_opt->setName($config_option_name);
                $conf_opt->setCategoryName('task panel');
                $conf_opt->setIsSystem(true);
                $conf_opt->setDefaultValue($cp->getShowInLists() ? '1' : '0');
                $conf_opt->setConfigHandlerClass('BoolConfigHandler');
                $conf_opt->save();

                $cp_data['is_visible'] = $cp->getShowInLists();
            } else {
                $cp_data['is_visible'] = user_config_option($config_option_name);
            }

            if (!isset($cps_definition[$cp->getOrder()]))
                $cps_definition[$cp->getOrder()] = array();
            $cps_definition[$cp->getOrder()][] = $cp_data;
        }
        $tmp = array();
        foreach ($cps_definition as $order => $cp_defs) {
            $tmp = array_merge($tmp, $cp_defs);
        }
        $cps_definition = $tmp;

        // Per-subtype "disabled" map for inline editing. A custom property is part of
        // a task's form (and therefore inline-editable) only when its own
        // object_subtype_id is 0 (common) or matches the task subtype, AND it is not
        // explicitly disabled for that subtype in object_subtype_properties (osp).
        // This mirrors object_subtypes_object_form_custom_prop_extra_conditions().
        // We emit only the is_disabled=1 rows for CPs that are in cps_definition, so
        // the client can apply the exact rule without shipping the whole osp table.
        $cp_disabled_by_subtype = array();
        if ($object_subtypes_active) {
            $cp_id_list = array();
            foreach ($cps_definition as $cp_def) {
                if (isset($cp_def['id']) && is_numeric($cp_def['id'])) {
                    $cp_id_list[] = (int) $cp_def['id'];
                }
            }
            if (count($cp_id_list) > 0) {
                $rows = DB::executeAll(
                    "SELECT object_subtype_id, property_id, is_disabled
                     FROM " . TABLE_PREFIX . "object_subtype_properties
                     WHERE is_disabled = 1 AND property_id IN (" . implode(',', $cp_id_list) . ")"
                );
                if (is_array($rows)) {
                    foreach ($rows as $row) {
                        $st  = (int) $row['object_subtype_id'];
                        $pid = (int) $row['property_id'];
                        if (!isset($cp_disabled_by_subtype[$st])) {
                            $cp_disabled_by_subtype[$st] = array();
                        }
                        $cp_disabled_by_subtype[$st][$pid] = 1;
                    }
                }
            }
        }
        tpl_assign('cp_disabled_by_subtype', $cp_disabled_by_subtype);

        tpl_assign('cps_definition', $cps_definition);

        $int_milestone_ids = array();
        foreach ($internalMilestones as $milestone) {
            $int_milestone_ids[] = $milestone->getId();
        }

        $milestone_ids = array_diff($milestone_ids, $int_milestone_ids);

        if (count($milestone_ids) == 0)
            $milestone_ids[] = 0;
        $ext_milestone_conditions = " `is_template` = false " . $pendingstr . ' AND `object_id` IN (' . implode(',', $milestone_ids) . ')';

        $externalMilestones = ProjectMilestones::instance()->findAll(array('conditions' => $ext_milestone_conditions));

        tpl_assign('tasks', $tasks);


        if (!$isJson) {

            $all_templates = COTemplates::instance()->findAll(array('conditions' => '`trashed_by_id` = 0 AND `archived_by_id` = 0'));

            tpl_assign('all_templates', $all_templates);

            if (user_config_option('task_display_limit') > 0 && count($tasks) > user_config_option('task_display_limit')) {
                tpl_assign('displayTooManyTasks', true);
                array_pop($tasks);
            }

            
            //These variables were not initialized before tp_assign.
            //But why are they passed? Are they used?
            $users='';
            $allUsers='';
            $companies='';
            
            tpl_assign('object_subtypes', array());
            tpl_assign('internalMilestones', $internalMilestones);
            tpl_assign('externalMilestones', $externalMilestones);
            tpl_assign('users', $users);
            tpl_assign('allUsers', $allUsers);
            tpl_assign('companies', $companies);

            $dateStart = '';
            $dateEnd = '';
            if (user_config_option('tasksUseDateFilters')) {
                if (strtotime(user_config_option('tasksDateStart'))) {//this return null if date is 0000-00-00 00:00:00
                    $dateStart = new DateTime('@' . strtotime(user_config_option('tasksDateStart')));
                    $dateStart = $dateStart->format(user_config_option('date_format'));
                }
                if (strtotime(user_config_option('tasksDateEnd'))) {//this return null if date is 0000-00-00 00:00:00
                    $dateEnd = new DateTime('@' . strtotime(user_config_option('tasksDateEnd')));
                    $dateEnd = $dateEnd->format(user_config_option('date_format'));
                }
            }

            $userPref = array();

            $showDimensionCols = explode(',', user_config_option('tasksShowDimensionCols'));

            // Determine which dimension IDs are inline-editable for tasks.
            // A dimension is editable inline only when it:
            //   (a) is linked to the task object type in dimension_object_type_contents AND is manageable, AND
            //   (b) does NOT have hide_member_selector_in_forms=1 in dimension_content_object_options
            //       (the advanced_core hook uses this flag to suppress selectors like "project_phases"
            //        from the task edit form even though they are in dimension_object_type_contents).
            $task_allowed_dim_rows = Dimensions::getAllowedDimensions($task_ot_id);
            $editable_dim_ids = array();
            if (!empty($task_allowed_dim_rows)) {
                // Bulk-fetch hidden-in-form dimension IDs in a single query (avoids N+1).
                // The dimension_content_object_options table belongs to advanced_core, so only
                // query it when that plugin is active (installs without it don't have the table).
                $hidden_dim_ids = array();
                $hidden_rows = array();
                if (Plugins::instance()->isActivePlugin('advanced_core')) {
                    $hidden_rows = DB::executeAll(
                        "SELECT dimension_id FROM " . TABLE_PREFIX . "dimension_content_object_options"
                        . " WHERE content_object_type_id = " . (int)$task_ot_id
                        . " AND `option` = 'hide_member_selector_in_forms'"
                        . " AND `value` = '1'"
                    );
                }
                if ($hidden_rows) {
                    foreach ($hidden_rows as $r) {
                        $hidden_dim_ids[(int)$r['dimension_id']] = true;
                    }
                }

                foreach ($task_allowed_dim_rows as $dim_row) {
                    $did = (int) $dim_row['dimension_id'];
                    if (!empty($dim_row['is_manageable']) && !isset($hidden_dim_ids[$did])) {
                        $editable_dim_ids[] = $did;
                    }
                }
            }

            // let plugins take dimensions out of the ones that can be edited inline
            Hook::fire('task_inline_editable_dimension_ids', array(), $editable_dim_ids);

            $userPref = array(
                'filterValue' => isset($filter_value) ? $filter_value : '',
                'filter' => $filter,
                'dateStart' => $dateStart,
                'dateEnd' => $dateEnd,
                'status' => $status,
            //    'showTime' => user_config_option('tasksShowTime'),
                'showTimeQuick' => user_config_option('tasksShowTimeQuick'),
                'showDates' => user_config_option('tasksShowDates'),
                'showStartDates' => user_config_option('tasksShowStartDates'),
                'showEndDates' => user_config_option('tasksShowEndDates'),
                'showAssignedTo' => user_config_option('tasksShowAssignedTo', 1),
                'showBy' => user_config_option('tasksShowAssignedBy'),
                'showClassification' => user_config_option('tasksShowClassification'),
                'showSubtasksStructure' => user_config_option('tasksShowSubtasksStructure'),
                'showTags' => user_config_option('tasksShowTags', 0),
                'showEmptyMilestones' => user_config_option('tasksShowEmptyMilestones', 1),
                'showTimeEstimates' => user_config_option('tasksShowTimeEstimates', 1),
                'showTotalTimeEstimates' => user_config_option('tasksShowTotalTimeEstimates', 1),
                'showTimePending' => user_config_option('tasksShowTimePending', 1),
                'showTimeWorked' => user_config_option('tasksShowTimeWorked', 1),
                'showTotalTimeWorked' => user_config_option('tasksShowTotalTimeWorked', 1),
                'showRemainingTime' => user_config_option('tasksShowRemainingTime', 0),
                'showTotalRemainingTime' => user_config_option('tasksShowTotalRemainingTime', 0),
                'showPercentCompletedBar' => user_config_option('tasksShowPercentCompletedBar', 1),
                'showQuickEdit' => user_config_option('tasksShowQuickEdit', 1),
                'showQuickComplete' => user_config_option('tasksShowQuickComplete', 1),
                'showQuickComment' => user_config_option('tasksShowQuickComment', 1),
                'showQuickAddSubTasks' => user_config_option('tasksShowQuickAddSubTasks', 1),
                'showQuickMarkAsStarted' => user_config_option('tasksShowQuickMarkAsStarted', 1),
                'templatesFirstInNewMenu' => user_config_option('tasksTemplatesFirstInNewMenu'),
                'showDimensionCols' => $showDimensionCols,
                'editableDimensionIds' => $editable_dim_ids,
                'groupBy' => $this->resolveGroupBy(user_config_option('tasksGroupBy')),
                'orderBy' => user_config_option('tasksOrderBy'),
                'listingOrder' => user_config_option('tasksListingOrder'),
                'previousPendingTasks' => user_config_option('tasksPreviousPendingTasks', 1),
                'defaultNotifyValue' => user_config_option('can notify from quick add'),
                'groupsPaginationCount' => user_config_option('tasksGroupsPaginationCount'),
            );

                
            if (user_config_option('show_start_time_action')) {
                $userPref['showTime'] = user_config_option('tasksShowTime');
            }
            
            foreach ($cps as $cp) {/* @var $cp CustomProperty */
                $config_option_name = 'tasksShowCP_' . $cp->getId();
                $userPref[$config_option_name] = user_config_option($config_option_name);
            }

            hook::fire('tasks_user_preferences', null, $userPref);

            tpl_assign('userPreferences', $userPref);

            tpl_assign('userPermissions', array('can_add' => ProjectTask::canAdd(logged_user(), active_context()) ? 1 : 0));

            ajx_set_no_toolbar(true);
        }
    }

    /**
     * View task page
     *
     * @access public
     * @param void
     * @return null
     */
    function view() {
        if (array_var($_REQUEST, "template_task")) {
            $task_list = TemplateTasks::instance()->findById(get_id());
            if (!($task_list instanceof TemplateTask)) {
                flash_error(lang('task list dnx'));
                ajx_current("empty");
                return;
            } // if
            $this->setTemplate(get_template_path('view', 'template_task'));
        } else {
            $task_list = ProjectTasks::instance()->findById(get_id());

            $this->addHelper('textile');

            if (!($task_list instanceof ProjectTask)) {
                flash_error(lang('task list dnx'));
                ajx_current("empty");
                return;
            } // if

            if (!$task_list->canView(logged_user())) {
                flash_error(lang('no access permissions'));
                ajx_current("empty");
                return;
            } // if
        }

        $can_manage_repetitive_properties_of_tasks = SystemPermissions::userHasSystemPermission(logged_user(), 'can_manage_repetitive_properties_of_tasks');
        tpl_assign('can_manage_repetitive_properties_of_tasks', $can_manage_repetitive_properties_of_tasks);

        //read object for this user
        $task_list->setIsRead(logged_user()->getId(), true);
        
        $last_task_of_repetition = null;
        $last_related_task_id = ProjectTasks::getLastRepetitiveTaskId($task_list->getId());
        if ($last_related_task_id > 0) {
        	$last_task_of_repetition = ProjectTasks::instance()->findById($last_related_task_id);
        }

        tpl_assign('last_task_of_repetition', $last_task_of_repetition);
        tpl_assign('task_list', $task_list);

        $this->addHelper('textile');
        ajx_extra_data(array("title" => $task_list->getObjectName(), 'icon' => 'ico-task'));
        ajx_set_no_toolbar(true);

        ApplicationReadLogs::createLog($task_list, ApplicationReadLogs::ACTION_READ);
    }

// view

    function print_task() {
        $this->setLayout("html");
        $task = ProjectTasks::instance()->findById(get_id());

        if (!($task instanceof ProjectTask)) {
            flash_error(lang('task list dnx'));
            ajx_current("empty");
            return;
        } // if

        if (!$task->canView(logged_user())) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        } // if

        tpl_assign('task', $task);
        $this->setTemplate('print_task');
    }

// print_task

    function print_tasks_list() {
        $this->setLayout("html");

        $request_conditions = $this->get_tasks_request_conditions();
        $conditions = $request_conditions['conditions'];

        $groupId = array_var($_REQUEST, 'groupId', null);
        $start = 0;
        $limit = null;
        $show_more_conditions = array("groupId" => $groupId, "start" => $start, "limit" => $limit);

        //Groups
        $groupBy = array_var($_REQUEST, 'tasksGroupBy', user_config_option('tasksGroupBy'));

        if (array_var($_REQUEST, 'tasksOrderBy', false)) {
            set_user_config_option('tasksOrderBy', array_var($_REQUEST, 'tasksOrderBy'), logged_user()->getId());
        }
        
        $gr_offset = 0;
        $groups = $this->getGroups($groupBy, $conditions, $show_more_conditions, true, false, $gr_offset, 99999);
        
        if (is_null($groups)) {
            $groups = array();
        }

        // Get subtasks
        $subtasks = array();
        foreach ($groups as $group) {
            foreach ($group['group_tasks'] as $task) {
                if (count(array_var($task, 'subtasksIds')) > 0) {
                    $t = ProjectTasks::instance()->findById($task['id']);
                    if ($t instanceof ProjectTask) {
                        $all_subtasks_info = $t->getAllSubtaskInfoInHierarchy($conditions);
                        $subtasks[$task['id']] = $all_subtasks_info;
                    }
                }
            }
        }

        // reorder tasks, put subtasks below the parent task
        if (count($subtasks) > 0) {
            foreach ($groups as &$group) {
                $old_tasks = $group['group_tasks'];
                $group['group_tasks'] = array();

                foreach ($old_tasks as $t) {
                    $group['group_tasks'][] = $t;

                    if (isset($subtasks[$t['id']])) {
                        foreach ($subtasks[$t['id']] as $subt) {
                            $group['group_tasks'][] = $subt;
                        }
                    }
                }
            }
            unset($group); // Break the reference to prevent issues with subsequent loops
        }
        // ----------------------

        $draw_options = json_decode(array_var($_REQUEST, 'draw_options'), true);

        $tasks_list_cols = json_decode(array_var($_REQUEST, 'tasks_list_cols'), true);

        $row_total_cols = json_decode(array_var($_REQUEST, 'row_total_cols'), true);

        tpl_assign('draw_options', $draw_options);
        tpl_assign('tasks_list_cols', $tasks_list_cols);
        tpl_assign('row_total_cols', $row_total_cols);
        tpl_assign('groups', $groups);
    }

    /**
     * Bulk-fetch all subtasks for the given groups in one query per depth level.
     * Returns array keyed by top-level parent id, value is a flat depth-first
     * ordered list of descendant arrays (same shape as the original
     * ProjectTask::getAllSubtaskInfoInHierarchy output).
     */
    private function bulk_fetch_export_subtasks(array $groups, $conditions) {
        $top_level_ids = array();
        foreach ($groups as $group) {
            if (!isset($group['group_tasks'])) continue;
            foreach ($group['group_tasks'] as $task) {
                if (count(array_var($task, 'subtasksIds')) > 0) {
                    $top_level_ids[] = (int) $task['id'];
                }
            }
        }
        if (empty($top_level_ids)) return array();

        // Children indexed by their immediate parent id, plus raw rows by id and
        // a map from any descendant id to its top-level ancestor id.
        $children_by_parent = array();
        $raw_by_id = array();
        $node_to_top = array_combine($top_level_ids, $top_level_ids);

        $current_level = $top_level_ids;
        $max_depth = 25; // safety guard for cyclic / unexpectedly deep trees

        $extra_perm_cond = '';
        if (!SystemPermissions::userHasSystemPermission(logged_user(), 'can_see_assigned_to_other_tasks')) {
            $extra_perm_cond = ' AND e.assigned_to_contact_id = ' . logged_user()->getId();
        }

        $base_conditions = is_string($conditions) ? $conditions : '';

        for ($depth = 1; $depth <= $max_depth; $depth++) {
            if (empty($current_level)) break;
            $ids_csv = implode(',', array_map('intval', array_unique($current_level)));
            $rows = ProjectTasks::instance()->listing(array(
                "select_columns" => array("e.*", "o.*"),
                "extra_conditions" => $base_conditions . " AND e.`parent_id` IN ($ids_csv)" . $extra_perm_cond,
                "count_results" => false,
                "fire_additional_data_hook" => false,
                "raw_data" => true,
            ))->objects;

            if (empty($rows)) break;

            $next_level = array();
            foreach ($rows as $r) {
                $cid = (int) $r['object_id'];
                $pid = (int) $r['parent_id'];
                if (!isset($node_to_top[$pid])) continue; // child of a node we didn't expand
                $raw_by_id[$cid] = $r;
                $children_by_parent[$pid][] = $cid;
                $node_to_top[$cid] = $node_to_top[$pid];
                $next_level[] = $cid;
            }
            $current_level = $next_level;
        }

        // Pre-warm the same caches getTasksInGroup warms for top-level tasks,
        // but for every subtask we just fetched. Without this, the per-task
        // get_custom_property_value_for_listing() loop falls into its cache-miss
        // branch and runs one findAll per (subtask, custom_property) pair —
        // observed as ~70k extra single-row queries on a 1283-subtask export.
        $all_subtask_ids = array_keys($raw_by_id);
        if (!empty($all_subtask_ids)) {
            ObjectMembers::instance()->getCachedObjectMembers($all_subtask_ids[0], $all_subtask_ids);
            if (method_exists('ProjectTasks', 'prefetchMembersForListing')) {
                ProjectTasks::prefetchMembersForListing($all_subtask_ids);
            }
            CustomPropertyValues::prefetchForObjects($all_subtask_ids);
            // Note: include_subtasks_ids=false in the getArrayInfo call below means
            // we don't need to warm prefetchSubtaskIds for subtasks.
        }

        // Depth-first walk per top-level parent to build the flat ordered list,
        // matching the original recursive ordering (children in fetch order).
        $subtasks = array();
        foreach ($top_level_ids as $tlid) {
            if (empty($children_by_parent[$tlid])) continue;
            $flat = array();
            $stack = array();
            $kids = $children_by_parent[$tlid];
            for ($i = count($kids) - 1; $i >= 0; $i--) {
                $stack[] = array($kids[$i], 1);
            }
            while (!empty($stack)) {
                $entry = array_pop($stack);
                $cid = $entry[0];
                $d   = $entry[1];
                if (!isset($raw_by_id[$cid])) continue;
                // Use the lean export hydrator; include_subtasks_ids=false because
                // the export doesn't use a subtask's own subtasksIds field
                // (we've already expanded the tree above).
                $info = ProjectTasks::getArrayInfoForExport($raw_by_id[$cid], false);
                $info['depth'] = $d;
                $flat[$cid] = $info;
                if (!empty($children_by_parent[$cid])) {
                    $grandkids = $children_by_parent[$cid];
                    for ($i = count($grandkids) - 1; $i >= 0; $i--) {
                        $stack[] = array($grandkids[$i], $d + 1);
                    }
                }
            }
            if (!empty($flat)) $subtasks[$tlid] = $flat;
        }
        return $subtasks;
    }

    /**
     * Collect every member id referenced via memPath across all rows in $groups
     * and load them in one query, populating Members::$members_cache. This
     * eliminates the per-row Members::getMemberById N+1 the memPath dimension
     * fallback would otherwise trigger.
     */
    private function prefetch_export_mempath_members(array $groups) {
        $ids = array();
        foreach ($groups as $group) {
            if (!isset($group['group_tasks'])) continue;
            foreach ($group['group_tasks'] as $task) {
                if (empty($task['memPath'])) continue;
                $mp_str = str_replace("'", '"', $task['memPath']);
                $mp_data = json_decode($mp_str, true);
                if (!is_array($mp_data)) continue;
                foreach ($mp_data as $dim_content) {
                    if (!is_array($dim_content)) continue;
                    foreach ($dim_content as $ot_key => $sub) {
                        if ($ot_key === 'is_assoc_dim') continue;
                        if ($ot_key === 'opt') {
                            foreach ($sub as $opt_mids) {
                                foreach ((array) $opt_mids as $mid) $ids[(int) $mid] = true;
                            }
                        } else {
                            foreach ((array) $sub as $mid) $ids[(int) $mid] = true;
                        }
                    }
                }
            }
        }
        if (empty($ids)) return;

        // Skip ids already cached.
        $missing = array();
        foreach (array_keys($ids) as $mid) {
            if (!isset(Members::$members_cache[$mid])) $missing[] = $mid;
        }
        if (empty($missing)) return;

        $members = Members::instance()->findAll(array(
            "conditions" => "id IN (" . implode(',', $missing) . ")",
        ));
        if (is_array($members)) {
            foreach ($members as $m) {
                if ($m instanceof Member) Members::$members_cache[$m->getId()] = $m;
            }
        }
    }

    function export_tasks_excel() {
        set_time_limit(0);
        ini_set('memory_limit', '1G');
        ajx_current("empty");

        $this->is_exporting = true;
        //$_t0 = microtime(true);
        //$_t_phase = $_t0;
        //$_log_phase = function($label) use (&$_t_phase, $_t0) {
        //    $now = microtime(true);
        //    Logger::log(sprintf(
        //        'export_tasks_excel: %s phase=%.2fs total=%.2fs peak_mem=%dMB',
        //        $label, $now - $_t_phase, $now - $_t0,
        //        (int) (memory_get_peak_usage(true) / (1024 * 1024))
        //    ), Logger::INFO);
        //    $_t_phase = $now;
        //};

        $can_use_phpspreadsheet = false;
        if (Plugins::instance()->isActivePlugin('advanced_core')) {
            Env::useLibrary('PhpSpreadsheet', 'advanced_core');
            if (class_exists('PhpOffice\PhpSpreadsheet\Spreadsheet')) {
                $can_use_phpspreadsheet = true;
            }
        }

        if (!$can_use_phpspreadsheet) {
            flash_error('PhpSpreadsheet library not found. Please make sure the Advanced Core plugin is active and contains the library.');
            ajx_extra_data(array("error" => "no_library"));
            return;
        }

        $request_conditions = $this->get_tasks_request_conditions();
        $conditions = $request_conditions['conditions'];

        $groupId = array_var($_REQUEST, 'groupId', null);
        $show_more_conditions = array("groupId" => $groupId, "start" => 0, "limit" => 9999);

        $groupBy = array_var($_REQUEST, 'tasksGroupBy', user_config_option('tasksGroupBy'));
        $gr_offset = 0;
        $groups = $this->getGroups($groupBy, $conditions, $show_more_conditions, true, false, $gr_offset, 99999);

        if (is_null($groups)) {
            $groups = array();
        }
        //        $_top_row_count = 0;
        //        foreach ($groups as $_g) { $_top_row_count += isset($_g['group_tasks']) ? count($_g['group_tasks']) : 0; }
        //        Logger::log("export_tasks_excel: groups=" . count($groups) . " top_level_tasks=" . $_top_row_count, Logger::INFO);
        //        $_log_phase('getGroups');

        // Bulk-fetch all subtasks level by level instead of one findById + recursive
        // walk per parent (the old loop was O(N*M^D) round-trips).
        $subtasks = $this->bulk_fetch_export_subtasks($groups, $conditions);
        //        $_sub_count = 0;
        //        foreach ($subtasks as $_s) { $_sub_count += count($_s); }
        //        Logger::log("export_tasks_excel: bulk_fetch_subtasks subtask_count=$_sub_count parents_with_subs=" . count($subtasks), Logger::INFO);
        //        $_log_phase('bulk_fetch_subtasks');

        if (count($subtasks) > 0) {
            foreach ($groups as &$group) {
                $old_tasks = $group['group_tasks'];
                $group['group_tasks'] = array();
                foreach ($old_tasks as $t) {
                    $group['group_tasks'][] = $t;
                    if (isset($subtasks[$t['id']])) {
                        foreach ($subtasks[$t['id']] as $subt) {
                            $group['group_tasks'][] = $subt;
                        }
                    }
                }
            }
            unset($group); // Break the reference to prevent issues with subsequent loops
        }

        // Warm Members::$members_cache for every member id referenced via memPath
        // across all rows (top-level + subtasks) before the row-rendering loop —
        // otherwise the memPath fallback in the loop triggers one findById per id.
        $this->prefetch_export_mempath_members($groups);
        //$_log_phase('prefetch_mempath_members');

        $raw_cols = json_decode(array_var($_REQUEST, 'tasks_list_cols'), true);
        if (!$raw_cols) {
            $raw_cols = array(
                array('id' => 'task_name', 'title' => lang('task'), 'row_field' => 'title'),
                array('id' => 'task_priority', 'title' => lang('priority'), 'row_field' => 'priority'),
                array('id' => 'task_due_date', 'title' => lang('due date'), 'row_field' => 'dueDate'),
                array('id' => 'task_assigned_to_id', 'title' => lang('to'), 'row_field' => 'assignedToContactId'),
            );
        }

        try {
            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        } catch (Exception $e) {
            Logger::log("Error creating spreadsheet: " . $e->getMessage(), Logger::ERROR);
            throw $e;
        }

        try {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(substr(lang('tasks'), 0, 31));

        $ot_id = ProjectTasks::instance()->getObjectTypeId();
        $definition = ProjectTasks::instance()->getDefinition($ot_id);

        // Headers
        $colIndex = 1;
        $export_cols = array();
        foreach ($raw_cols as $col_info) {
            $js_id = $col_info['id'];
            if ($js_id == 'task_actions' || $js_id == 'task_quick_actions') continue;
            
            $headerText = isset($col_info['title']) ? $col_info['title'] : $js_id;
            // Clean title which might contain HTML (e.g. from icons)
            $headerText = strip_tags($headerText);
            
            $sheet->setCellValueByColumnAndRow($colIndex++, 1, $headerText);
            $export_cols[] = $col_info;
        }
        
        $last_col_index = $colIndex - 1;
        if ($last_col_index > 0) {
            $last_col_letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($last_col_index);
            $headerRange = 'A1:' . $last_col_letter . '1';
            $sheet->getStyle($headerRange)->getFont()->setBold(true);
            $sheet->getStyle($headerRange)->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB('E7E7E7');
        }

        // $_log_phase('header + spreadsheet init');

        // Data
        $rowIndex = 2;
        foreach ($groups as $group) {
            // Add group header row if there are tasks in this group
            if (!empty($group['group_tasks'])) {
                $groupName = isset($group['group_name']) ? $group['group_name'] : 'Untitled Group';

                // Insert group header spanning across all columns
                $sheet->setCellValueByColumnAndRow(1, $rowIndex, $groupName);
                if ($last_col_index > 1) {
                    $lastColLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($last_col_index);
                    $sheet->mergeCells('A' . $rowIndex . ':' . $lastColLetter . $rowIndex);
                }

                // Style the group header
                $groupRowRange = 'A' . $rowIndex . ':' . \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($last_col_index) . $rowIndex;
                $sheet->getStyle($groupRowRange)->getFont()->setBold(true)->setSize(12);
                $sheet->getStyle($groupRowRange)->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB('D9D9D9');
                $sheet->getStyle($groupRowRange)->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT);

                $rowIndex++; // Move to next row for tasks
            }

            foreach ($group['group_tasks'] as $task_data) {
                // Flatten custom properties if present
                if (isset($task_data['custom_properties']) && is_array($task_data['custom_properties'])) {
                    foreach ($task_data['custom_properties'] as $cp_entry) {
                        $task_data['cp_' . $cp_entry['id']] = $cp_entry['value'];
                    }
                }
                
                // Flatten members (dimensions)
                if (isset($task_data['members_data']) && is_array($task_data['members_data'])) {
                    foreach ($task_data['members_data'] as $m_entry) {
                        // Skip members with empty names - they'll be resolved from memPath later
                        if ($m_entry['name'] === '' || $m_entry['name'] === null) continue;

                        $dim_id = $m_entry['dimension_id'];
                        $m_ot_id = $m_entry['object_type_id'];

                        // Try various key formats used by ExtJS for dimension columns
                        $dim_keys = array(
                            'dimension_' . $dim_id,
                            'task_dimension_' . $dim_id,
                            'dimmembertypeid_' . $dim_id . '_' . $m_ot_id,
                            'task_clasification' . $dim_id,
                            'task_clasification_dim_' . $dim_id,
                            'task_clasification_' . $dim_id,
                            'task_clasification' . $dim_id . '-' . $m_ot_id,
                            'task_clasification_dim_' . $dim_id . '-' . $m_ot_id,
                            'task_clasification_' . $dim_id . '-' . $m_ot_id,
                            'dimension_' . $dim_id . '-' . $m_ot_id,
                            'task_dimension_' . $dim_id . '-' . $m_ot_id,
                            'dim_' . $dim_id,
                            'dim_' . $dim_id . '-' . $m_ot_id
                        );
                        
                        foreach ($dim_keys as $dk) {
                            if (!isset($task_data[$dk]) || $task_data[$dk] === '' || is_numeric($task_data[$dk])) {
                                $task_data[$dk] = $m_entry['name'];
                            } else if (strpos($task_data[$dk], $m_entry['name']) === false) {
                                $task_data[$dk] .= ', ' . $m_entry['name'];
                            }
                        }
                    }
                }

                if (isset($task_data['workspacePaths']) && is_array($task_data['workspacePaths'])) {
                    $task_data['workspacePaths'] = implode(', ', $task_data['workspacePaths']);
                }

                $colIndex = 1;
                foreach ($export_cols as $col_info) {
                    $js_id = $col_info['id'];
                    $row_field = isset($col_info['row_field']) ? $col_info['row_field'] : $js_id;
                    
                    $array_key = $row_field;
                    if ($array_key == 'title') $array_key = 'name';

                    // Improved matching logic for keys that might have 'task_' prefix or different naming in backend
                    if ($array_key == 'ogTasks.buildTaskPercentCompletedBar(task)' || $js_id == 'task_percent_completed_bar') {
                        $array_key = 'percentCompleted';
                    }

                    if (!isset($task_data[$array_key]) || $task_data[$array_key] === '') {
                        $test_key = $array_key;
                        if (substr($test_key, 0, 5) === 'task_') $test_key = substr($test_key, 5);
                        
                        $mappings = array(
                            'assigned_to' => 'atName',
                            'assigned_to_id' => 'assignedToContactId',
                            'assignedToId' => 'atName', // Frontend uses assignedToId but backend has atName for display and assignedToContactId for ID
                            'milestone' => 'milestoneId',
                            'due_date' => 'dueDate',
                            'start_date' => 'startDate',
                            'created_by' => 'createdById',
                            'completed_by' => 'completedById',
                            'percent_completed' => 'percentCompleted',
                            'percent' => 'percentCompleted',
                            'estimatedTime' => 'timeEstimateString',
                            'totalTimeEstimateString' => 'totalTimeEstimateString',
                        );
                        
                        if (isset($task_data[$test_key]) && $task_data[$test_key] !== '') {
                            $array_key = $test_key;
                        } else if (isset($mappings[$test_key]) && isset($task_data[$mappings[$test_key]]) && $task_data[$mappings[$test_key]] !== '') {
                            $array_key = $mappings[$test_key];
                        }
                    }
                    
                    $val = array_var($task_data, $array_key);

                    // Fallback for dimension columns: direct lookup from members_data and memPath
                    if (($val === null || $val === '') && strpos($js_id, 'task_clasification') === 0) {
                        $dim_part = substr($js_id, strlen('task_clasification'));
                        // Handle _dim_ prefix variant
                        if (substr($dim_part, 0, 5) === '_dim_') {
                            $dim_part = substr($dim_part, 5);
                        }
                        $col_dim_id = $dim_part;
                        $col_ot_id = null;
                        if (strpos($dim_part, '-') !== false) {
                            $parts = explode('-', $dim_part);
                            $col_dim_id = $parts[0];
                            $col_ot_id = $parts[1];
                        }

                        // Try members_data first (non-empty names only)
                        if (isset($task_data['members_data']) && is_array($task_data['members_data'])) {
                            $dim_names = array();
                            foreach ($task_data['members_data'] as $md) {
                                if ($md['dimension_id'] == $col_dim_id && $md['name'] !== '') {
                                    if ($col_ot_id === null || $md['object_type_id'] == $col_ot_id) {
                                        $dim_names[] = $md['name'];
                                    }
                                }
                            }
                            if (!empty($dim_names)) {
                                $val = implode(', ', array_unique($dim_names));
                            }
                        }

                        // If still empty, resolve from memPath (which includes all members with proper IDs)
                        if (($val === null || $val === '') && isset($task_data['memPath']) && $task_data['memPath'] !== '') {
                            $mp_str = str_replace("'", '"', $task_data['memPath']);
                            $mp_data = json_decode($mp_str, true);
                            if (is_array($mp_data) && isset($mp_data[$col_dim_id])) {
                                $dim_content = $mp_data[$col_dim_id];
                                $resolved_names = array();

                                foreach ($dim_content as $ot_key => $member_ids_list) {
                                    if ($ot_key === 'is_assoc_dim') continue;

                                    if ($ot_key === 'opt') {
                                        // Optimization members stored under 'opt' key
                                        foreach ($member_ids_list as $opt_ot_id => $opt_mids) {
                                            if ($col_ot_id !== null && $opt_ot_id != $col_ot_id) continue;
                                            foreach ((array)$opt_mids as $mid) {
                                                $memb = Members::getMemberById($mid);
                                                if ($memb) {
                                                    $mname = $memb->getDisplayName();
                                                    if ($mname !== '') $resolved_names[] = $mname;
                                                }
                                            }
                                        }
                                    } else {
                                        // Regular members: ot_key is the object_type_id
                                        if ($col_ot_id !== null && $ot_key != $col_ot_id) continue;
                                        foreach ((array)$member_ids_list as $mid) {
                                            $memb = Members::getMemberById($mid);
                                            if ($memb) {
                                                $mname = $memb->getDisplayName();
                                                if ($mname !== '') $resolved_names[] = $mname;
                                            }
                                        }
                                    }
                                }

                                if (!empty($resolved_names)) {
                                    $val = implode(', ', array_unique($resolved_names));
                                }
                            }
                        }
                    }

                    // For unassigned tasks, use "Unassigned" instead of "Anyone"
                    if ($array_key == 'atName' && $val == lang('anyone')) {
                        $val = lang('unassigned');
                    }
                    
                    // If the value is not found in the root, check in additional_data or custom_properties
                    $val_from_plugin = false;
                    $val_from_cp = false;
                    if (($val === null || $val === '') || (is_numeric($val) && $val == 0 && in_array($array_key, array('estimated_cost_string', 'executed_cost_string', 'estimated_price_string', 'earned_value_string')))) {
                        if (isset($task_data['additional_data'][$js_id])) {
                            $val = $task_data['additional_data'][$js_id];
                            if (is_array($val) && isset($val['html'])) {
                                $val = $val['html'];
                            }
                            $val_from_plugin = true;
                        } else if (isset($task_data['additional_data'][$test_key])) {
                            $val = $task_data['additional_data'][$test_key];
                            if (is_array($val) && isset($val['html'])) {
                                $val = $val['html'];
                            }
                            $val_from_plugin = true;
                        } else if (isset($task_data['custom_properties']) && is_array($task_data['custom_properties'])) {
                            foreach ($task_data['custom_properties'] as $cp_data) {
                                if ('cp_' . $cp_data['id'] == $js_id || 'cp_' . $cp_data['id'] == $array_key) {
                                    $val = $cp_data['value'];
                                    $val_from_cp = true;
                                    break;
                                }
                            }
                        }
                    }
                    
                    // Determine DB column and type for formatting
                    $db_col = $js_id;
                    if (substr($db_col, 0, 5) === 'task_') $db_col = substr($db_col, 5);
                    if ($db_col == 'name') $db_col = 'text';

                    $type = null;
                    if (isset($definition[$db_col])) {
                        $type = $definition[$db_col]['type'];
                    } else {
                        $snake_col = Inflector::underscore($db_col);
                        if (isset($definition[$snake_col])) {
                            $type = $definition[$snake_col]['type'];
                            $db_col = $snake_col;
                        } else if (substr($db_col, 0, 3) === 'cp_') {
                            $type = DATA_TYPE_STRING; 
                        }
                    }
                    if (!$type) $type = DATA_TYPE_STRING;

                    // Force date-only format for start_date and due_date (no time component)
                    if ($type == DATA_TYPE_DATETIME && in_array($db_col, array('due_date', 'start_date'))) {
                        $type = DATA_TYPE_DATE;
                    }

                    // If it's a field we know is an object but the definition might say integer, force object type to get name
                    if ($type == DATA_TYPE_INTEGER && (substr($db_col, -3) === '_id' || in_array($db_col, array('assigned_to', 'milestone', 'created_by', 'completed_by')))) {
                        $type = DATA_TYPE_OBJECT;
                    }

                    $formattedVal = '';
                    if ($array_key == 'memPath' && $val != '') {
                        $val = str_replace("'", '"', $val);
                        $path_data = json_decode($val, true);
                        if (is_array($path_data)) {
                            $names = array();
                            foreach ($path_data as $dim_id => $dim_content) {
                                if (!is_array($dim_content)) continue;
                                foreach ($dim_content as $ot_id => $sub_content) {
                                    if ($ot_id === 'opt') {
                                        foreach ($sub_content as $type_id => $mids) {
                                            foreach ((array)$mids as $mid) {
                                                $m = Members::getMemberById($mid);
                                                if ($m) $names[] = $m->getName();
                                            }
                                        }
                                    } else if (is_array($sub_content)) {
                                        foreach ($sub_content as $mid) {
                                            $m = Members::getMemberById($mid);
                                            if ($m) $names[] = $m->getName();
                                        }
                                    }
                                }
                            }
                            $formattedVal = implode(', ', array_unique($names));
                        }
                    } else if ($val_from_cp || $val_from_plugin) {
                        // Values from custom_properties and plugins are already pre-formatted
                        // Use them as-is (strip HTML only)
                        $formattedVal = ($val !== null && $val !== '') ? strip_tags($val) : '';
                    } else if ($type == DATA_TYPE_OBJECT && !is_numeric($val) && $val != '') {
                        // Already formatted as name (string)
                        $formattedVal = $val;
                    } else {
                        // Convert timestamps to DateTimeValue for format_value_to_print
                        if (($type == DATA_TYPE_DATE || $type == DATA_TYPE_DATETIME) && is_numeric($val) && $val > 0) {
                            $val = new DateTimeValue($val);
                        }
                        $formattedVal = format_value_to_print($db_col, $val, $type, $ot_id);
                    }

                    $formattedVal = strip_tags($formattedVal);
                    if ($formattedVal == '--' || $formattedVal == ' ') $formattedVal = '';

                    if ($js_id == 'task_name' && isset($task_data['depth']) && $task_data['depth'] > 0) {
                        $indent = '';
                        for ($i = 0; $i < $task_data['depth']; $i++) {
                            $indent .= '    ';
                        }
                        $formattedVal = $indent . '┕ ' . $formattedVal;
                    }

                    // Set the cell value - use explicit string type for pre-formatted values to prevent
                    // PhpSpreadsheet from auto-interpreting date-like strings as dates
                    if ($formattedVal !== '' && ($val_from_cp || $val_from_plugin || substr($db_col, 0, 3) === 'cp_')) {
                        $sheet->setCellValueExplicitByColumnAndRow($colIndex, $rowIndex, $formattedVal, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    } else {
                        $sheet->setCellValueByColumnAndRow($colIndex, $rowIndex, $formattedVal);
                    }
                    $colIndex++;
                }
                $rowIndex++;
            }

            // Write totals row for this group
            if (!empty($group['group_tasks'])) {
                $has_totals = false;
                foreach ($export_cols as $col_info) {
                    $gtf = isset($col_info['group_total_field']) ? $col_info['group_total_field'] : '';
                    if ($gtf !== '') {
                        $has_totals = true;
                        break;
                    }
                }
                if ($has_totals) {
                    $colIndex = 1;
                    foreach ($export_cols as $col_info) {
                        $col_id = $col_info['id'];
                        $gtf = isset($col_info['group_total_field']) ? $col_info['group_total_field'] : '';
                        if ($col_id == 'task_name') {
                            $sheet->setCellValueByColumnAndRow($colIndex, $rowIndex, lang('total') . ':');
                        } else if ($gtf !== '' && isset($group[$gtf]) && $group[$gtf] !== '') {
                            $totalVal = strip_tags($group[$gtf]);
                            $sheet->setCellValueByColumnAndRow($colIndex, $rowIndex, $totalVal);
                        }
                        $colIndex++;
                    }
                    // Style the totals row
                    $totalsRange = 'A' . $rowIndex . ':' . $last_col_letter . $rowIndex;
                    $sheet->getStyle($totalsRange)->getFont()->setBold(true);
                    $rowIndex++;
                }
            }

            // Add empty row after each group for better readability
            if (!empty($group['group_tasks'])) {
                $rowIndex++;
            }
        }
        //Logger::log("export_tasks_excel: wrote $rowIndex rows", Logger::INFO);
        //$_log_phase('row write loop');

        // Fixed widths per column. setAutoSize(true) would force PhpSpreadsheet
        // to font-metric-measure every cell at save time — by far the slowest
        // step in the export and the main reason large exports timed out.
        $width_for = function($col_info) {
            $id = isset($col_info['id']) ? $col_info['id'] : '';
            $rf = isset($col_info['row_field']) ? $col_info['row_field'] : '';
            if ($id === 'task_name' || $rf === 'name' || $rf === 'title') return 45;
            if ($rf === 'description') return 60;
            if (strpos($id, 'task_clasification') === 0 || strpos($id, 'dimension_') === 0 || strpos($id, 'task_dimension_') === 0) return 25;
            if (strpos($id, 'cp_') === 0 || strpos($rf, 'cp_') === 0) return 20;
            if (in_array($rf, array('dueDate', 'startDate', 'createdOn', 'completedOn', 'updated_on'))) return 18;
            if (strpos($rf, 'time_string') !== false || strpos($rf, 'TimeString') !== false || strpos($rf, 'cost_string') !== false || strpos($rf, 'price_string') !== false) return 16;
            if (in_array($rf, array('priority', 'percentCompleted', 'percent_completed'))) return 12;
            if (in_array($rf, array('atName', 'assignedToContactId', 'createdById', 'completedById'))) return 22;
            return 20;
        };
        $colIdx = 1;
        foreach ($export_cols as $col_info) {
            $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx))
                  ->setWidth($width_for($col_info));
            $colIdx++;
        }

        $filename = 'tasks_export_'.gen_id().'.xlsx';
        $filepath = ROOT.'/tmp/'.$filename;
        
        $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save($filepath);
        // $_log_phase('writer save');

        ajx_extra_data(array("filename" => $filename));

        } catch (Exception $e) {
            Logger::log("Error during task export: " . $e->getMessage(), Logger::ERROR);
            flash_error(lang('error exporting to excel') . ': ' . $e->getMessage());
            ajx_extra_data(array("error" => $e->getMessage()));
        }
        $this->is_exporting = false;
    }

    /**
     * Add new task
     *
     * @access public
     * @param void
     * @return null
     */
    function add_task() {
        //is template task?
        // Frontend sends template_task 1 and template_id, or 0 if it's a new template
        $isTemplateTask = false;
        if (array_var($_REQUEST, 'template_task') == true) {
            $isTemplateTask = true;
            if (array_var($_REQUEST, 'template_id')) {
                $template_id = array_var($_REQUEST, 'template_id');
            } else {
                $template_id = 0;
            }
            tpl_assign('template_id', $template_id);

            tpl_assign('additional_tt_params', array_var($_REQUEST, 'additional_tt_params'));
        }

        if (logged_user()->isGuest()) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }

        $email = null;
        $context = active_context();
		$member_ids = get_members_from_request();
        if (is_array($member_ids) && count($member_ids) > 0) {
            $context = Members::instance()->findAll(array('conditions' => 'id IN (' . implode(',', $member_ids) . ')'));
        }
        $context_member_count = 0;
        foreach ($context as $c) {
            if ($c instanceof Member)
                $context_member_count++;
        }


        $notAllowedMember = '';
        if ($context_member_count > 0 && !ProjectTask::canAdd(logged_user(), $context, $notAllowedMember) && !$isTemplateTask) {
            if (!str_starts_with($notAllowedMember, '-- req dim --')) {
                flash_error(get_can_add_error_message($notAllowedMember, lang('tasks')));
                ajx_current("empty");
                return;
            }
        }

        //is template task?
        if (array_var($_REQUEST, 'template_task') == true) {
            $task = new TemplateTask();
            $this->setTemplate(get_template_path('add_template_task', 'template_task'));
        } else {
            $task = new ProjectTask();
        }

        $task_data = array_var($_POST, 'task');
        if (is_array($task_data)) {
            if (str_starts_with($notAllowedMember, '-- req dim --')) {
                $msg = lang('must choose at least one member of', str_replace_first('-- req dim --', '', $notAllowedMember, $in));
                flash_error($msg);
                ajx_current("empty");
                return;
            }
            foreach ($task_data as $k => &$v) {
                $v = remove_scripts($v);
            }
        }

        if (!is_array($task_data)) {
            // set layout for modal form
            if (array_var($_REQUEST, 'modal')) {
                $this->setLayout("json");
                tpl_assign('modal', true);
            }

            $dd = getDateValue(array_var($_POST, 'task_due_date', ''));
            if ($dd instanceof DateTimeValue) {
                $duetime = getTimeValue(array_var($_POST, 'task_due_time'));
                if (is_array($duetime)) {
                    $dd->setHour(array_var($duetime, 'hours'));
                    $dd->setMinute(array_var($duetime, 'mins'));
                }
                $task->setUseDueTime(is_array($duetime));
            }
            $sd = getDateValue(array_var($_POST, 'task_start_date', ''));
            if ($sd instanceof DateTimeValue) {
                $starttime = getTimeValue(array_var($_POST, 'task_start_time'));
                if (is_array($starttime)) {
                    $sd->setHour(array_var($starttime, 'hours'));
                    $sd->setMinute(array_var($starttime, 'mins'));
                }
                $task->setUseStartTime(is_array($starttime));
            }

            $time_estimate = (array_var($_POST, 'hours', 0) * 60) + array_var($_POST, 'minutes', 0);
            if (config_option("wysiwyg_tasks")) {
                $text_post = preg_replace("/[\n|\r|\n\r]/", '', array_var($_POST, 'text', ''));
            } else {
                $text_post = array_var($_POST, 'text', '');
            }

			$assigned_to_contact_id = array_var($_REQUEST, 'assigned_to_contact_id', 0);
			if (!is_numeric($assigned_to_contact_id)) {
				$assigned_to_contact_id = 0;
			}

            $task_data = array(
                'milestone_id' => array_var($_REQUEST, 'milestone_id', 0),
                'project_id' => 1,
                'name' => array_var($_REQUEST, 'name', ''),
                'assigned_to_contact_id' => $assigned_to_contact_id,
                'selected_members_ids' => json_decode(array_var($_POST, 'members', null)),
                'parent_id' => array_var($_REQUEST, 'parent_id', 0),
                'priority' => array_var($_POST, 'priority', ProjectTasks::PRIORITY_NORMAL),
                'text' => $text_post,
                'start_date' => $sd,
                'due_date' => $dd,
                'time_estimate' => $time_estimate,
                'is_template' => array_var($_POST, "is_template", array_var($_GET, "is_template", false)),
                'percent_completed' => array_var($_POST, "percent_completed", ''),
                'object_subtype' => array_var($_POST, "object_subtype", config_option('default task co type')),
                'send_notification_subscribers' => user_config_option("can notify subscribers"),
                'is_manual_percent_completed' => $task->getIsManualPercentCompleted(),
            ); // array
            //if is subtask copy parent dates and assigned
            if (array_var($_REQUEST, 'parent_id', 0)) {
                $parent_task = ProjectTasks::instance()->findById(array_var($_REQUEST, 'parent_id'));
                if ($parent_task instanceof ProjectTask) {
                    $dd = $parent_task->getDueDate() instanceof DateTimeValue ? $parent_task->getDueDate() : null;
                    if ($dd instanceof DateTimeValue && $parent_task->getUseDueTime()) {
                        $dd->advance($parent_task->getTimezoneValue());
                    }
                    $task->setUseDueTime($parent_task->getUseDueTime());

                    $sd = $parent_task->getStartDate() instanceof DateTimeValue ? $parent_task->getStartDate() : null;
                    if ($sd instanceof DateTimeValue && $parent_task->getUseStartTime()) {
                        $sd->advance($parent_task->getTimezoneValue());
                    }
                    $task->setUseStartTime($parent_task->getUseStartTime());

                    $task_data['start_date'] = $sd;
                    $task_data['due_date'] = $dd;

                    //copy assigned
                    $task_data['assigned_to_contact_id'] = $parent_task->getAssignedToContactId();

                    //copy milestone
                    $task_data['milestone_id'] = $parent_task->getMilestoneId();

                    //copy clasification
                    $parent_member_ids = $parent_task->getMemberIds();
                    Hook::fire('modify_subtasks_member_ids', array('task' => $task, 'parent' => $parent_task), $parent_member_ids);
                    $task_data['selected_members_ids'] = $parent_member_ids;
					$task->setMemberIds($parent_member_ids);
                }
            }

            if (Plugins::instance()->isActivePlugin('mail')) {
                $from_email = array_var($_GET, 'from_email');
                $email = MailContents::instance()->findById($from_email);
                if ($email instanceof MailContent) {
                    $task_data['name'] = $email->getSubject();
                    $task_data['text'] = lang('create task from email description', $email->getSubject(), $email->getFrom(), $email->getTextBody());
                    $task_data['selected_members_ids'] = $email->getMemberIds();
					$task->setMemberIds($email->getMemberIds());
                    tpl_assign('from_email', $email);
                }
            }

            tpl_assign('additional_onsubmit', array_var($_REQUEST, 'additional_onsubmit'));
        } // if

        $can_manage_repetitive_properties_of_tasks = SystemPermissions::userHasSystemPermission(logged_user(), 'can_manage_repetitive_properties_of_tasks');
        tpl_assign('can_manage_repetitive_properties_of_tasks', $can_manage_repetitive_properties_of_tasks);

        if (array_var($_GET, 'replace')) {
            ajx_replace(true);
        }

        tpl_assign('task_data', $task_data);
		$task->setFromAttributes($task_data);
        tpl_assign('task', $task);
        tpl_assign('pending_task_id', 0);

        $subtasks = array();
		$subtasks_data = array_var($_POST, 'multi_assignment');
		if (isset($subtasks_data)) {
			if (is_array($subtasks_data)) {
				$subtasks = $subtasks_data;
			} else if (is_string($subtasks_data)) {
				$subtasks = json_decode(array_var($_POST, 'multi_assignment'), true);
			}
		}
        tpl_assign('multi_assignment', $subtasks);

        if (is_array(array_var($_POST, 'task'))) {
            // Adds a new task via POST
            try {
                $estimated_price = array_var(array_var($_POST, 'task'),'estimated_price');
                $estimated_price = str_replace(',', '', $estimated_price);
                $task_data['estimated_price'] = $estimated_price;
                // order
                $task->setOrder(ProjectTasks::maxOrder(array_var($task_data, "parent_id", 0), array_var($task_data, "milestone_id", 0)));

                // Update subtasks percent completed if parent has manually set percent completed
                $this->updateSubtasksPercentCompleted($task, $task_data);

                try {
                    $task_data['due_date'] = getDateValue(array_var($_POST, 'task_due_date'));
                    $task_data['start_date'] = getDateValue(array_var($_POST, 'task_start_date'));
                } catch (Exception $e) {
                    throw new Exception(lang('date format error', date_format_tip(user_config_option('date_format'))));
                }

                if ($task_data['due_date'] instanceof DateTimeValue) {
                    $duetime = getTimeValue(array_var($_POST, 'task_due_time'));
                    if (is_array($duetime)) {
                        $task_data['due_date']->setHour(array_var($duetime, 'hours'));
                        $task_data['due_date']->setMinute(array_var($duetime, 'mins'));
                        $task_data['due_date']->advance(logged_user()->getUserTimezoneValue() * -1);
                    }
                    $task_data['use_due_time'] = is_array($duetime);
                }
                if ($task_data['start_date'] instanceof DateTimeValue) {
                    $starttime = getTimeValue(array_var($_POST, 'task_start_time'));
                    if (is_array($starttime)) {
                        $task_data['start_date']->setHour(array_var($starttime, 'hours'));
                        $task_data['start_date']->setMinute(array_var($starttime, 'mins'));
                        $task_data['start_date']->advance(logged_user()->getUserTimezoneValue() * -1);
                    }
                    $task_data['use_start_time'] = is_array($starttime);
                }


                if ($task_data['start_date'] instanceof DateTimeValue && $task_data['due_date'] instanceof DateTimeValue) {
                    if ($task_data['start_date']->getTimestamp() > $task_data['due_date']->getTimestamp()) {
                        throw new Exception(lang('start date cannot be greater than due date'));
                    }
                }


                $task_data['is_template'] = $isTemplateTask;
                $err_msg = $this->setRepeatOptions($task_data);
                if ($err_msg) {
                    throw new Exception($err_msg);
                }

                if (config_option("wysiwyg_tasks")) {
                    $task_data['type_content'] = "html";
                    $task_data['text'] = process_wysiwyg_html_content(array_var($task_data, 'text'));
                } else {
                    $task_data['type_content'] = "text";
                }
                $task_data['object_type_id'] = $task->getObjectTypeId();
				$member_ids = get_members_from_request();
				if (!is_array($member_ids)) {
					$member_ids = array();
				}
				$from_email_id = (int) array_var($task_data, 'from_email', 0);
				if ($from_email_id <= 0) {
					$from_email_id = (int) array_var($_REQUEST, 'from_email', 0);
				}
				if ($from_email_id > 0 && Plugins::instance()->isActivePlugin('mail')) {
					$src_mail = MailContents::instance()->findById($from_email_id);
					if ($src_mail instanceof MailContent && $src_mail->canView(logged_user())) {
						$mail_member_ids = $src_mail->getMemberIds();
						if (is_array($mail_member_ids) && count($mail_member_ids) > 0) {
							$member_ids = array_values(array_unique(array_merge($member_ids, $mail_member_ids)));
						}
					}
				}

                $task->setFromAttributes($task_data);
                if (!can_task_assignee(logged_user())) {
                    flash_error(lang('no access permissions'));
                    ajx_current("empty");
                    return;
                }
                // check if user can assing task to other users
                if ($task->getAssignedToContactId() != logged_user()->getId() && !SystemPermissions::userHasSystemPermission(logged_user(), 'can_see_assigned_to_other_tasks')) {
                	//throw new Exception(lang('no access permissions'));
                	$task->setAssignedToContactId(logged_user()->getId());
                }
                
                $totalMinutes = ((int)array_var($task_data, 'time_estimate_hours', 0) * 60) + (int)(array_var($task_data, 'time_estimate_minutes', 0));
                $task->setTimeEstimate($totalMinutes);

                $id = array_var($_GET, 'id', 0);
                if (!$id && is_array($task_data)) {
                    $id = (int) array_var($task_data, 'parent_id', 0);
                }
                if ($task instanceof TemplateTask) {
                    //evt_add("template task added", array("id_template_task" => $file->getId()));

                    $parent = TemplateTasks::instance()->findById($id);
                    if ($parent instanceof TemplateTask) {
                        $task->setParentId($id);
                        $member_ids = merge_subtask_member_ids($member_ids, $parent->getMemberIds());
                    }

                    //template id
                    $task->setTemplateId($template_id);
                } else {
                    $parent = ProjectTasks::instance()->findById($id);
                    if ($parent instanceof ProjectTask) {
                        $task->setParentId($id);
                        // keep what the user classified in the form (e.g. the labor category);
                        // the parent only completes the dimensions the form does not have
                        $parent_member_ids = $parent->getMemberIds();
                        Hook::fire('modify_subtasks_member_ids', array('task' => $task, 'parent' => $parent), $parent_member_ids);
                        $member_ids = merge_subtask_member_ids($member_ids, $parent_member_ids);
                    }
                }

                if ($task->getParentId() > 0 && $task->hasChild($task->getParentId())) {
                    flash_error(lang('task child of child error'));
                    ajx_current("empty");
                    return;
                }

                if ($task instanceof TemplateTask) {
                    $task->setSessionId(logged_user()->getId());
                }

                Hook::fire('update_calculated_and_manual_data', $task_data, $task);

                DB::beginWork();
                $task->save();


                // dependencies
                if (config_option('use tasks dependencies')) {
                    $previous_tasks = array_var($task_data, 'previous');
                    if (is_array($previous_tasks)) {
                        foreach ($previous_tasks as $ptask) {
                            if ($ptask == $task->getId())
                                continue;
                            $dep = ProjectTaskDependencies::instance()->findById(array('previous_task_id' => $ptask, 'task_id' => $task->getId()));
                            if (!$dep instanceof ProjectTaskDependency) {
                                $dep = new ProjectTaskDependency();
                                $dep->setPreviousTaskId($ptask);
                                $dep->setTaskId($task->getId());
                                $dep->save();
                            }
                        }
                    }
                }


                if (array_var($_GET, 'copyId', 0) > 0) {
                    // copy remaining stuff from the task with id copyId
                    $toCopy = ProjectTasks::instance()->findById(array_var($_GET, 'copyId'));
                    if ($toCopy instanceof ProjectTask) {
                        ProjectTasks::copySubTasks($toCopy, $task, array_var($task_data, 'is_template', false));
                    }
                }

                // Default subscribers according to configuration
                prepare_task_subscribers_post($task, true);

                //Link objects
                $object_controller = new ObjectController();

                if (!is_null($member_ids)) {
                    if ($task instanceof TemplateTask) {
                        $object_controller->add_to_members($task, $member_ids, null, false);
                    } else {
                        $object_controller->add_to_members($task, $member_ids);
                    }
                }
                $notify_subscribers = user_config_option("can notify subscribers");
                $is_template = $task instanceof TemplateTask;
                $object_controller->add_subscribers($task, null, !$is_template, $notify_subscribers);
                $object_controller->link_to_new_object($task);
                $object_controller->add_custom_properties($task);

                $object_controller->add_reminders($task);


                if (config_option('multi_assignment') && Plugins::instance()->isActivePlugin('crpm')) {
                    $subtasks = array_var($_POST, 'multi_assignment');
                    Hook::fire('save_subtasks', array('task' => $task, 'is_new' => true), $subtasks);
                    Hook::fire('calculate_estimated_executed_financials', array(), $task);
                }

                if ($task instanceof ProjectTask) {
                    $generated_count = $this->repetitive_task($task, array());

                    // reload all tasks, to ensure that all new tasks are shown
                    if ($generated_count > 0) {
                    	$_REQUEST['reload'] = true;
                    }
                }

                //for calculate member status we save de task again after the object have the members
                $task->save();

                DB::commit();

                // save subtasks added in 'subtasks' tab
                DB::beginWork();
                $sub_member_ids = $member_ids;
                Hook::fire('modify_subtasks_member_ids', array('task' => $task, 'parent' => $parent), $sub_member_ids);
                $sub_tasks_to_log = $this->saveSubtasks($task, array_var($task_data, 'subtasks'), $sub_member_ids);
                DB::commit();

                foreach ($sub_tasks_to_log['add'] as $st_to_log) {
                    ApplicationLogs::createLog($st_to_log, ApplicationLogs::ACTION_ADD);
                }
                foreach ($sub_tasks_to_log['edit'] as $st_to_log) {
                    ApplicationLogs::createLog($st_to_log, ApplicationLogs::ACTION_EDIT);
                }
                foreach ($sub_tasks_to_log['trash'] as $st_to_log) {
                    ApplicationLogs::createLog($st_to_log, ApplicationLogs::ACTION_TRASH);
                }


                //Send Template task to view
                if ($task instanceof TemplateTask) {
                    $objectId = $task->getObjectId();
                    $id = $task->getId();
                    $objectTypeName = $task->getObjectTypeName();
                    $objectName = $task->getObjectName();
                    $manager = get_class($task->manager());
                    $milestoneId = $task instanceof TemplateTask ? $task->getMilestoneId() : '0';
                    $subTasks = array();
                    $parentId = $task->getParentId();
                    $ico = "ico-task";
                    $action = "add";
					$template_controller = new TemplateController();
                    $object = $template_controller->prepareObject($objectId, $id, $objectName, $objectTypeName, $manager, $action, $milestoneId, $subTasks, $parentId, $ico, $task->getObjectTypeId(), $task->isRepetitive());

                    $template_task_data = array('object' => $object);

                    if (array_var($_REQUEST, 'additional_tt_params')) {
                        $additional_tt_params = json_decode(str_replace("'", '"', array_var($_REQUEST, 'additional_tt_params')), true);
                        foreach ($additional_tt_params as $k => $v)
                            $template_task_data[$k] = $v;
                    }

                    if (!array_var($_REQUEST, 'modal')) {
                        evt_add("template object added", $template_task_data);
                    }
                }

                // notify asignee
                $exclude_from_notification = array();
                $exclude_from_notification[$task->getAssignedToContactId()] = $task->getAssignedToContactId();
                if (array_var($task_data, 'send_notification')) {
                    if (($task instanceof ProjectTask) && ($task->getAssignedToContactId() != $task->getAssignedById())) {
                        try {
                            Notifier::taskAssigned($task);
                        } catch (Exception $e) {
                            evt_add("debug", $e->getMessage());
                        } // try
                    }

                    // notify asignee for subtasks
                    foreach ($sub_tasks_to_log['assigned'] as $st_to_log) {
                        if ($st_to_log instanceof ProjectTask && $st_to_log->getAssignedToContactId() != $st_to_log->getAssignedById()) {
                            try {
                                $exclude_from_notification[$st_to_log->getAssignedToContactId()] = $st_to_log->getAssignedToContactId();
                                Notifier::taskAssigned($st_to_log);
                            } catch (Exception $e) {
                                evt_add("debug", $e->getMessage());
                            } // try
                        }
                    }
                }

                //notify subscribers
                $isSilent = true;
                if ((array_var($task_data, 'send_notification_subscribers'))) {
                    $isSilent = false;
                }
                
                ApplicationLogs::createLog($task, ApplicationLogs::ACTION_ADD, null, $isSilent, true, null, $exclude_from_notification);

                if (array_var($_REQUEST, 'modal')) {

                    ajx_current("empty");
                    $this->setLayout("json");
                    $this->setTemplate(get_template_path("empty"));

                    // reload task info because plugins may have updated some task info (for example: name prefix)
                    if ($is_template) {
                        $task = TemplateTasks::instance()->findById($task->getId());
                    } else {
                        $task = ProjectTasks::instance()->findById($task->getId());
                    }

                    $params = array('msg' => lang('success add task list', $task->getObjectName()), 'task' => $task->getArrayInfo(), 'reload' => array_var($_REQUEST, 'reload'));
                    if ($task instanceof TemplateTask) {
                        $params['msg'] = lang('success add template', $task->getObjectName());
                        $params['object'] = $template_task_data['object'];
                    }

                    if (array_var($_REQUEST, 'reload')) {
                        evt_add("reload current panel");
                    }

                    print_modal_json_response($params, true, array_var($_REQUEST, 'use_ajx'));
                } else {
                    if ($task instanceof TemplateTask) {
                        flash_success(lang('success add template', $task->getObjectName()));
                    } else {
                        flash_success(lang('success add task list', $task->getObjectName()));
                    }
                    if (array_var($task_data, 'inputtype') != 'taskview') {
                        ajx_current("back");
                    } else {
                        ajx_current("reload");
                    }
                }

                $null = null;
                Hook::fire('after_task_controller_add_task', array('task' => $task), $null);

				// reload all the task parents in the list
				$this->reload_task_parents_in_list($task);
                
                return $task;
                
            } catch (Exception $e) {
                DB::rollback();
                if (array_var($_REQUEST, 'modal')) {
                    $this->setLayout("json");
                    $this->setTemplate(get_template_path("empty"));
                    print_modal_json_response(array('errorCode' => 1, 'errorMessage' => $e->getMessage(), 'showMessage' => 1), true, array_var($_REQUEST, 'use_ajx'));
                } else {
                    flash_error($e->getMessage());
                }
                ajx_current("empty");
            } // try
        } // if
    }

// add_task

    /**
     * Save subtasks added in task form, at 'subtasks' tab
     * @param $parent_task: ProjectTask - The parent task to set in the subtasks to save
     * @param $subtasks_data: array - An array with all the subtasks data
     * @param $member_ids: array with the member ids to classify the subtasks
     * @return array with the application logs to generate
     */
    private function saveSubtasks($parent_task, $subtasks_data, $member_ids) {
        $to_log = array('add' => array(), 'edit' => array(), 'trash' => array(), 'assigned' => array());
        $subs = $parent_task->getSubscriberIds();
        $subs_array = array();
        foreach ($subs as $sid)
            $subs_array['user_' . $sid] = 1;

        if ($parent_task instanceof ProjectTask && is_array($subtasks_data)) {
            foreach ($subtasks_data as $stdata) {
                $st = null;
                if ($stdata['id'] > 0) {
                    $st = ProjectTasks::instance()->findById($stdata['id']);
                    // subtask has been deleted, delete object and continue with next subtask
                    if ($stdata['deleted'] == 1 && $st instanceof ProjectTask) {
                        /* $st->trash(false);
                          $st->save(); */
                        DB::execute("UPDATE " . TABLE_PREFIX . "objects SET trashed_by_id=" . logged_user()->getId() . ", trashed_on=NOW() WHERE id=" . $st->getId());
                        $to_log['trash'][] = $st;
                        continue;
                    }
                }

                $new_subtask = false;
                // new subtask
                if (!$st instanceof ProjectTask) {
                    $st = new ProjectTask();
                    $new_subtask = true;
                }

                if (trim($stdata['name'] == ''))
                    continue;

                $changed = false;
                if ($st->getObjectName() != $stdata['name'] || $st->getAssignedToContactId() != $stdata['assigned_to']) {
                    $changed = true;
                }

                if ($new_subtask || $changed) {

                    if ($stdata['assigned_to'] > 0 && $stdata['assigned_to'] != $st->getAssignedToContactId()) {
                        $to_log['assigned'][] = $st;
                    }

                    if ($new_subtask) {
                        //if is new subtask copy parent dates
                        $dd = $parent_task->getDueDate();
                        if ($dd instanceof DateTimeValue) {
                            $st->setDueDate($dd);
                        }
                        $st->setUseDueTime($parent_task->getUseDueTime());

                        $sd = $parent_task->getStartDate();
                        if ($sd instanceof DateTimeValue) {
                            $st->setStartDate($sd);
                        }
                        $st->setUseStartTime($parent_task->getUseStartTime());

                        //copy milestone
                        $st->setMilestoneId($parent_task->getMilestoneId());
                    }

                    $st->setParentId($parent_task->getId());
                    $st->setObjectName($stdata['name']);
                    $st->setAssignedToContactId($stdata['assigned_to']);
                    $st->setPriority(array_var($stdata, 'priority', ProjectTasks::PRIORITY_NORMAL));
                    $st->setTypeContent(config_option("wysiwyg_tasks") ? 'html' : 'text');
                    $st->save();

                    $object_controller = new ObjectController();
                    $object_controller->add_to_members($st, $member_ids);

                    $st_subs_array = $subs_array;
                    if ($stdata['assigned_to'] > 0 && !in_array($stdata['assigned_to'], $subs)) {
                        $st_subs_array['user_' . $stdata['assigned_to']] = 1;
                    }
                    $notify_subscribers = user_config_option("can notify subscribers");
                    $object_controller->add_subscribers($st, $st_subs_array, true, $notify_subscribers);

                    if ($new_subtask)
                        $to_log['add'][] = $st;
                    else
                        $to_log['edit'][] = $st;
                }
            }
        }

        return $to_log;
    }

    /**
     * Copy task
     *
     * @access public
     * @param void
     * @return null
     */
    function copy_task() {
        if (logged_user()->isGuest()) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }

        $notAllowedMember = '';
        if (!ProjectTask::canAdd(logged_user(), active_context(), $notAllowedMember)) {
            flash_error(get_can_add_error_message($notAllowedMember, lang('tasks')));
            ajx_current("empty");
            return;
        } // if

        $id = get_id();
        $task = ProjectTasks::instance()->findById($id);
        if (!$task instanceof ProjectTask) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }
        // Set the layout for the modal form, as add_task() does. It also flags the form as modal so its
        // action carries ajax=1: without it the save request is answered with the modal json followed by the
        // ajax response json (two concatenated objects), the client can't parse it and the modal closes
        // without any message or refresh even though the copy was saved.
        if (array_var($_REQUEST, 'modal')) {
            $this->setLayout("json");
            tpl_assign('modal', true);
        }

        $title = $task instanceof TemplateTask ? $task->getObjectName() : lang("copy of", $task->getObjectName());
        $dd = $task->getDueDate() instanceof DateTimeValue ? $task->getDueDate()->advance($task->getTimezoneValue(), false) : null;
        $sd = $task->getStartDate() instanceof DateTimeValue ? $task->getStartDate()->advance($task->getTimezoneValue(), false) : null;
        
        $task_data = array(
            'milestone_id' => $task->getMilestoneId(),
            'title' => $title,
            'name' => $title, //Alias for title
            'due_date' => getDateValue($dd),
            'start_date' => getDateValue($sd),
            'assigned_to_contact_id' => $task->getAssignedToContactId(),
            'parent_id' => $task->getParentId(),
            'priority' => $task->getPriority(),
            'time_estimate' => $task->getTimeEstimate(),
            'text' => $task->getText(),
            'copyId' => $task->getId(),
            'percent_completed' => $task->getPercentCompleted(),
            'is_manual_percent_completed' => $task->getIsManualPercentCompleted(),
        	'selected_members_ids' => $task->getMemberIds(),
        	//'subtasks' => $subtasks,
        ); // array
        $newtask = new ProjectTask();
		
		// Set attributes to new task object
		$newtask->setFromAttributes($task_data);
		// Set the dates in this way to prevent timezone errors
		$newtask->setStartDate($task->getStartDate());
		$newtask->setDueDate($task->getDueDate());

        if ($task->getUseStartTime()) {
            $newtask->setUseStartTime($task->getUseStartTime());
        }
        if ($task->getUseDueTime()) {
            $newtask->setUseDueTime($task->getUseDueTime());
        }
		$newtask->setMemberIds($task->getMemberIds());
        Hook::fire('task_clone_more_attributes', array('original' => $task, 'copy' => $newtask), $null);
        tpl_assign('task_data', $task_data);
        tpl_assign('task', $newtask);
        tpl_assign('base_task', $task);
        tpl_assign('pending_task_id', 0);
        tpl_assign('multi_assignment', array());
        tpl_assign('req_channel', array_var($_REQUEST, 'req_channel'));
        tpl_assign('can_manage_repetitive_properties_of_tasks', SystemPermissions::userHasSystemPermission(logged_user(), 'can_manage_repetitive_properties_of_tasks'));
        $this->setTemplate("add_task");
    }

// copy_task

    /**
     * Edit task
     *
     * @access public
     * @param void
     * @return null
     */
    function edit_task() {
        $isTemplateTask = false;
        if (array_var($_REQUEST, 'template_task') == true) {
            $isTemplateTask = true;
        }
        if (logged_user()->isGuest()) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }
        $this->setTemplate('add_task');

        if (array_var($_REQUEST, "template_task")) {
            $task = TemplateTasks::instance()->findById(array_var($_REQUEST, "template_task_id", get_id()));
            $this->setTemplate(get_template_path('add_template_task', 'template_task'));
            if (array_var($_REQUEST, 'template_id')) {
                $template_id = array_var($_REQUEST, 'template_id');
            } else {
                $template_id = $task->getTemplateId();
            }

            tpl_assign('additional_tt_params', array_var($_REQUEST, 'additional_tt_params'));

            tpl_assign('template_id', $template_id);
            if (!($task instanceof TemplateTask)) {
                flash_error(lang('task list dnx'));
                ajx_current("empty");
                return;
            } // if
        } else {
            $task = ProjectTasks::instance()->findById(get_id());
            if (!($task instanceof ProjectTask)) {
                flash_error(lang('task list dnx'));
                ajx_current("empty");
                return;
            } // if

            if (!$task->canEdit(logged_user())) {
                flash_error(lang('no access permissions'));
                ajx_current("empty");
                return;
            } // if		
        }

        //save original time data from task to calculate time diference and apply to related tasks if is necessary
        $previous_start_date = $task->getStartDate();
        $previous_due_date = $task->getDueDate();

        $can_manage_repetitive_properties_of_tasks = SystemPermissions::userHasSystemPermission(logged_user(), 'can_manage_repetitive_properties_of_tasks');

        if ($can_manage_repetitive_properties_of_tasks) {
            $last_related_task_id = ProjectTasks::getLastRepetitiveTaskId($task->getId());

            if ($last_related_task_id > 0 && $last_related_task_id != $task->getId()) {
                $last_repetitive_task = ProjectTasks::instance()->findById($last_related_task_id);
            }
        }

        if (array_var($_GET, 'replace')) {
            ajx_replace(true);
        }

        $task_data = array_var($_POST, 'task');
        $time_estimate = ((int)array_var($_POST, 'hours', 0) * 60) + (int)array_var($_POST, 'minutes', 0);
        if ($time_estimate > 0) {
            $estimatedTime = $time_estimate;
        } else {
            $estimatedTime = $task->getTimeEstimate();
        }
        if (!is_array($task_data)) {
            // set layout for modal form
            if (array_var($_REQUEST, 'modal')) {
                $this->setLayout("json");
                tpl_assign('modal', true);
            }

            if (isset($last_repetitive_task) && $last_repetitive_task instanceof ProjectTask) {
                $this->getRepeatOptions($last_repetitive_task, $occ, $rsel1, $rsel2, $rsel3, $rnum, $rend, $rjump);
            } else {
                $this->getRepeatOptions($task, $occ, $rsel1, $rsel2, $rsel3, $rnum, $rend, $rjump);
            }

            $dd = $task->getDueDate() instanceof DateTimeValue ? $task->getDueDate() : null;
            if ($dd instanceof DateTimeValue && $task->getUseDueTime()) {
                $dd->advance($task->getTimezoneValue());
            }
            $sd = $task->getStartDate() instanceof DateTimeValue ? $task->getStartDate() : null;
            if ($sd instanceof DateTimeValue && $task->getUseStartTime()) {
                $sd->advance($task->getTimezoneValue());
            }

            $post_dd = null;
            if (array_var($_POST, 'task_due_date')) {
                $post_dd = getDateValue(array_var($_POST, 'task_due_date'));
                if ($post_dd instanceof DateTimeValue) {
                    $duetime = getTimeValue(array_var($_POST, 'task_due_time'));
                    if (is_array($duetime)) {
                        $post_dd->setHour(array_var($duetime, 'hours'));
                        $post_dd->setMinute(array_var($duetime, 'mins'));
                        $post_dd->advance($task->getTimezoneValue());
                    }
                }
            }

            $post_st = null;
            if (array_var($_POST, 'task_start_date')) {
                $post_st = getDateValue(array_var($_POST, 'task_start_date'));
                if ($post_st instanceof DateTimeValue) {
                    $starttime = getTimeValue(array_var($_POST, 'task_start_time'));
                    if (is_array($starttime)) {
                        $post_st->setHour(array_var($starttime, 'hours'));
                        $post_st->setMinute(array_var($starttime, 'mins'));
                        $post_st->advance($task->getTimezoneValue());
                    }
                }
            }
            if (config_option("wysiwyg_tasks")) {
                $text_post = preg_replace("/[\n|\r|\n\r]/", '', array_var($_POST, 'text', $task->getText()));
            } else {
                $text_post = array_var($_POST, 'text', $task->getText());
            }

            $count_timeslots = count(Timeslots::getTimeslotsByObject($task));

            $task_data = array(
                'name' => array_var($_POST, 'name', $task->getObjectName()),
                'text' => $text_post,
                'milestone_id' => array_var($_POST, 'milestone_id', $task->getMilestoneId()),
                'due_date' => getDateValue($post_dd, $dd),
                'start_date' => getDateValue($post_st, $sd),
                'parent_id' => $task->getParentId(),
                'assigned_to_contact_id' => array_var($_POST, 'assigned_to_contact_id', $task->getAssignedToContactId()),
                'selected_members_ids' => json_decode(array_var($_POST, 'members', null)),
                'priority' => array_var($_POST, 'priority', $task->getPriority()),
                'time_estimate' => $estimatedTime,
                'percent_completed' => $task->getPercentCompleted(),
                'count_timeslots' => $count_timeslots,
                'forever' => $task->getRepeatForever(),
                'rend' => $rend,
                'rnum' => $rnum,
                'rjump' => $rjump,
                'rsel1' => $rsel1,
                'rsel2' => $rsel2,
                'rsel3' => $rsel3,
                'occ' => $occ,
                'repeat_by' => $task->getRepeatBy(),
                'object_subtype' => array_var($_POST, "object_subtype", ($task->getObjectSubtype() != 0 ? $task->getObjectSubtype() : config_option('default task co type'))),
                'type_content' => $task->getTypeContent(),
                'multi_assignment' => $task->getColumnValue('multi_assignment', 0),
                'send_notification_subscribers' => user_config_option("can notify subscribers"),
                'apply_milestone_subtasks' => config_option('apply_milestone_subtasks'),
                'is_manual_percent_completed' => $task->getIsManualPercentCompleted(),
            ); // array
            //control dates of parent and subtasks
            $task_data ['type_control'] = "";
            $parent_data = $task->getParent();
            if ($parent_data) {
                $task_data ['type_control'] = "child";
                $task_data ['control_title'] = $parent_data->getObjectName();
                $task_data ['control_due_date'] = $parent_data->getDueDate() instanceof DateTimeValue ? $parent_data->getDueDate()->getTimestamp() + $parent_data->getTimezoneValue() : null;
                $task_data ['control_start_date'] = $parent_data->getStartDate() instanceof DateTimeValue ? $parent_data->getStartDate()->getTimestamp() + $parent_data->getTimezoneValue() : null;
            }
            $subtask_data = $task->getAllSubTasks();
            if ($subtask_data) {
                $task_data ['type_control'] = "father";
                $task_data ['control_title'] = $task->getObjectName();
                $task_data ['control_due_date'] = getDateValue($post_dd, $dd) instanceof DateTimeValue ? getDateValue($post_dd, $dd)->getTimestamp() : null;
                $task_data ['control_start_date'] = getDateValue($post_st, $sd)instanceof DateTimeValue ? getDateValue($post_st, $sd)->getTimestamp() : null;
            }
        } // if
        //I find all those related to the task to find out if the original
        $task_related = ProjectTasks::findByRelated($task->getObjectId());
        if (!$task_related) {
            //is not the original as the original look plus other related
            if ($task->getOriginalTaskId() != "0") {
                $task_related = ProjectTasks::findByTaskAndRelated($task->getObjectId(), $task->getOriginalTaskId());
            }
        }
        if ($task_related) {
            $pending_id = 0;
            foreach ($task_related as $t_rel) {
                if ($task->getStartDate() <= $t_rel->getStartDate() && $task->getDueDate() <= $t_rel->getDueDate() && !$t_rel->isCompleted()) {
                    $pending_id = $t_rel->getId();
                    break;
                }
            }
            tpl_assign('pending_task_id', $pending_id);
            tpl_assign('task_related', true);
        } else {
            tpl_assign('pending_task_id', 0);
            tpl_assign('task_related', false);
        }
        tpl_assign('task', $task);
        tpl_assign('task_data', $task_data);

        tpl_assign('can_manage_repetitive_properties_of_tasks', $can_manage_repetitive_properties_of_tasks);


        if (is_array(array_var($_POST, 'task'))) {
            $estimated_price = array_var(array_var($_POST, 'task'),'estimated_price');
            $estimated_price = str_replace(',', '', $estimated_price);
            $task_data['estimated_price'] = $estimated_price;
            foreach ($task_data as $k => &$v) {
                $v = remove_scripts($v);
            }

            // Update subtasks percent completed if parent has manually set percent completed and is changed
            $stop_execution = $this->updateSubtasksPercentCompleted($task, $task_data);
            
            if($stop_execution === true) {
                // If updateSubtasksPercentCompleted returns true, stop execution
                ajx_current("empty");
                return;
            }

            $send_edit = false;
            if ($task->getAssignedToContactId() == array_var($task_data, 'assigned_to_contact_id')) {
                $send_edit = true;
            }
            $contact_ot_id = ObjectTypes::findByName('person')->getId();
            $previous_member_ids = $task->getMemberIds(array($contact_ot_id));

            $old_owner = $task->getAssignedTo();
            if (array_var($task_data, 'parent_id') == $task->getId()) {
                flash_error(lang("task own parent error"));
                ajx_current("empty");
                return;
            }

            // timezone offset to apply in dates
            $zone_offset = $task->getTimezoneValue();
            if (array_var($_REQUEST, 'timezone_edited') && array_var($_REQUEST, 'timezone_id')) {
                $zone_id = array_var($_REQUEST, 'timezone_id');
                $zone_offset = Timezones::getTimezoneOffset($zone_id);
                $task_data['timezone_id'] = $zone_id;
                $task_data['timezone_value'] = $zone_offset;
            }

            try {
				$old_content_object = $task->generateOldContentObjectData();
            	
                try {
                    $task_data['due_date'] = getDateValue(array_var($_POST, 'task_due_date'));
                    $task_data['start_date'] = getDateValue(array_var($_POST, 'task_start_date'));
                } catch (Exception $e) {
                    throw new Exception(lang('date format error', date_format_tip(user_config_option('date_format'))));
                }

                if ($task_data['due_date'] instanceof DateTimeValue) {
                    $duetime = getTimeValue(array_var($_POST, 'task_due_time'));
                    if (is_array($duetime)) {
                        $task_data['due_date']->setHour(array_var($duetime, 'hours'));
                        $task_data['due_date']->setMinute(array_var($duetime, 'mins'));
                        $task_data['due_date']->advance($zone_offset * -1);
                    }
                    $task_data['use_due_time'] = is_array($duetime);
                }
                if ($task_data['start_date'] instanceof DateTimeValue) {
                    $starttime = getTimeValue(array_var($_POST, 'task_start_time'));
                    if (is_array($starttime)) {
                        $task_data['start_date']->setHour(array_var($starttime, 'hours'));
                        $task_data['start_date']->setMinute(array_var($starttime, 'mins'));
                        $task_data['start_date']->advance($zone_offset * -1);
                    }
                    $task_data['use_start_time'] = is_array($starttime);
                }

                if ($task_data['start_date'] instanceof DateTimeValue && $task_data['due_date'] instanceof DateTimeValue) {
                    if ($task_data['start_date']->getTimestamp() > $task_data['due_date']->getTimestamp()) {
                        throw new Exception(lang('start date cannot be greater than due date'));
                    }
                }

                //control date subtask whit parent
                if (array_var($_POST, 'control_dates') == "child") {
                    $parent = $task->getParent();
                    if ($parent->getStartDate() instanceof DateTimeValue && $task_data['start_date'] instanceof DateTimeValue) {
                        if ($task_data['start_date']->getTimestamp() < $parent->getStartDate()->getTimestamp()) {
                            $parent->setStartDate($task_data['start_date']);
                            $parent->setUseStartTime($task_data['use_start_time']);
                        }
                    } else {
                        $parent->setStartDate($task_data['start_date']);
                        $parent->setUseStartTime(array_var($task_data, 'use_start_time', 0));
                    }
                    if ($parent->getDueDate() instanceof DateTimeValue && $task_data['due_date'] instanceof DateTimeValue) {
                        if ($task_data['due_date']->getTimestamp() > $parent->getDueDate()->getTimestamp()) {
                            $parent->setDueDate($task_data['due_date']);
                            $parent->setUseDueTime($task_data['use_due_time']);
                        }
                    } else {
                        $parent->setDueDate($task_data['due_date']);
                        $parent->setUseDueTime(array_var($task_data, 'use_due_time', 0));
                    }
                    // calculate and set estimated time
                    $totalMinutes = ((int)array_var($task_data, 'time_estimate_hours') * 60) + (int)(array_var($task_data, 'time_estimate_minutes'));
                    $parent->setTimeEstimate($totalMinutes);
                    $parent->save();
                }
                $task_data['is_template'] = $isTemplateTask;
                $err_msg = $this->setRepeatOptions($task_data);
                if ($err_msg) {
                    throw new Exception($err_msg);
                }

                if (!isset($task_data['parent_id'])) {
                    $task_data['parent_id'] = 0;
                }

				$member_ids = get_members_from_request();

                // keep old dates to check for subtasks
                $old_start_date = $task->getStartDate();
                $old_due_date = $task->getDueDate();

                // Save previous parent task to recalculate total values and percent complete
                $recalculate_old_parent = false;
                if($task->getParentId() > 0 && $task->getParentId() != $task_data['parent_id']){
                    $old_parent = $task->getParent();
                    if ($old_parent instanceof ProjectTask) {
                        $recalculate_old_parent = true;
                    }
                }

                if (config_option("wysiwyg_tasks")) {
                    $task_data['type_content'] = "html";
                    $task_data['text'] = process_wysiwyg_html_content(array_var($task_data, 'text'));
                } else {
                    $task_data['type_content'] = "text";
                }
                $task->setFromAttributes($task_data);


                $totalMinutes = ((int)array_var($task_data, 'time_estimate_hours') * 60) + (int)(array_var($task_data, 'time_estimate_minutes'));
                $task->setTimeEstimate($totalMinutes);

                if ($task->getParentId() > 0 && $task->hasChild($task->getParentId())) {
                    flash_error(lang('task child of child error'));
                    ajx_current("empty");
                    return;
                }

                if (isset($task_data['percent_completed']) && $task_data['percent_completed'] >= 0 && $task_data['percent_completed'] <= 100) {
                    $task->setPercentCompleted($task_data['percent_completed']);
                }
                Hook::fire('update_calculated_and_manual_data', $task_data, $task);

                DB::beginWork();
                
                if (!$task->isCompleted() && $can_manage_repetitive_properties_of_tasks) {
                	if (isset($last_repetitive_task) && $last_repetitive_task instanceof ProjectTask) {
                		// current task is not the last of the repetition
                		$this->updateLastTaskRepetitive($last_repetitive_task, $task);
	                    $this->resetRepeatProperties($task);
                	} else if ($last_related_task_id > 0 && !$last_repetitive_task instanceof ProjectTask) {
                		// current task is the last of the repetition
                		// get the unmodified task from the database
                	/*	$old_original_task = ProjectTasks::instance()->findById($task->getId(), true);
                		// generate the next repetition to keep the "template" of the rep.
                		$last_repetitive_task = $this->generate_new_repetitive_instance($old_original_task);
                		// clear current task's repetition options
                		if ($last_repetitive_task instanceof ProjectTask) {
	                		$task->clearRepeatOptions();
                		}
                		// reload all tasks, to ensure that all new tasks are shown
                		$_REQUEST['reload'] = true;*/
                	}
                }

                $task->save(); 
                $task->calculatePercentComplete();

                if ($recalculate_old_parent) {
                    $old_parent->save();
                    $old_parent->calculatePercentComplete();
                }

                // dependencies
                if (config_option('use tasks dependencies')) {
                    $previous_tasks = array_var($task_data, 'previous');
                    if (is_array($previous_tasks)) {
                        foreach ($previous_tasks as $ptask) {
                            if ($ptask == $task->getId())
                                continue;
                            $dep = ProjectTaskDependencies::instance()->findById(array('previous_task_id' => $ptask, 'task_id' => $task->getId()));
                            if (!$dep instanceof ProjectTaskDependency) {
                                $dep = new ProjectTaskDependency();
                                $dep->setPreviousTaskId($ptask);
                                $dep->setTaskId($task->getId());
                                $dep->save();
                            }
                        }

                        $saved_ptasks = ProjectTaskDependencies::instance()->findAll(array('conditions' => 'task_id = ' . $task->getId()));
                        foreach ($saved_ptasks as $pdep) {
                            if (!in_array($pdep->getPreviousTaskId(), $previous_tasks))
                                $pdep->delete();
                        }
                    } else {
                        ProjectTaskDependencies::instance()->delete('task_id = ' . $task->getId());
                    }
                }

                prepare_task_subscribers_post($task, false);

                $object_controller = new ObjectController();
                if (!is_null($member_ids)) {
                    if ($isTemplateTask) {
                        $object_controller->add_to_members($task, $member_ids, null, false);
                    } else {
                        $object_controller->add_to_members($task, $member_ids);
                    }
                }
                $is_template = $task instanceof TemplateTask;
                $notify_subscribers = user_config_option("can notify subscribers");
                
                $object_controller->add_subscribers($task, null, !$is_template, $notify_subscribers);
                $object_controller->link_to_new_object($task);
                $object_controller->add_custom_properties($task);

                if (!$task->isCompleted()) { //to make sure the task it is not completed yet, and that it has subscribed people
                    $old_reminders = ObjectReminders::getByObject($task);

                    $object_controller->add_reminders($task); //adding the new reminders, if any
                    $object_controller->update_reminders($task, $old_reminders); //updating the old ones

                    if (logged_user() instanceof Contact &&
                            (!is_array($old_reminders) || count($old_reminders) == 0) &&
                            (user_config_option("add_task_autoreminder") &&
                            logged_user()->getId() != $task->getAssignedToContactId() || //if the user is going to set up reminders for tasks assigned to its colleagues
                            user_config_option("add_self_task_autoreminder") && 
                            logged_user()->getId() == $task->getAssignedToContactId() //if the user is going to set up reminders for his own tasks
                            )
                        ) { //if there is no asignee, but it still has subscribers
                        $reminder = new ObjectReminder();
                        $def = explode(",", user_config_option("reminders_tasks"));
                        $minutes = $def[2] * $def[1];
                        $reminder->setMinutesBefore($minutes);
                        $reminder->setType($def[0]);
                        $reminder->setContext("due_date");
                        $reminder->setObject($task);
                        $reminder->setUserId(0);
                        $date = $task->getDueDate();
                        if ($date instanceof DateTimeValue) {
                            $rdate = new DateTimeValue($date->getTimestamp() - $minutes * 60);
                            $reminder->setDate($rdate);
                        }
                        $reminder->save();
                    }
                }
              
                // copy members to subtask only for tasks, not template tasks
                $changed_dimension_ids = array();
                if ($task instanceof ProjectTask) {
                    if (!is_array($member_ids) || count($member_ids) == 0)
                        $member_ids = array(0);
                    
                    Hook::fire('modify_subtasks_member_ids', array('task' => $task, 'parent' => isset($parent) ? $parent : null), $member_ids);
                    $members = Members::instance()->findAll(array('conditions' => "id IN (" . implode(',', $member_ids) . ")"));
                    
                    if($previous_member_ids != $member_ids){ 
						// apply the classification changes to all the subtasks, only in the
						// dimensions this save changed: the rest keep the classification they have
						$changed_dimension_ids = changed_classification_dimension_ids($previous_member_ids, $member_ids);
                        $task->apply_members_to_subtasks($members, true, $changed_dimension_ids);

						// apply the classification changes to related time entries and expenses
						$task->override_related_objects_classification();
                    }
                } 

                // apply values to subtasks
                $assigned_to = $task->getAssignedToContactId();
                $subtasks = $task->getAllSubTasks();
                $milestone_id = $task->getMilestoneId();
                $apply_ms = array_var($task_data, 'apply_milestone_subtasks');
                $apply_at = array_var($task_data, 'apply_assignee_subtasks', '');
                foreach ($subtasks as $sub) {
                    $modified = false;
                    //if ($apply_at || !($sub->getAssignedToContactId() > 0)) {
                    if ($apply_at) {
                        $sub->setAssignedToContactId($assigned_to);
                        $modified = true;
                    }
                    if ($apply_ms) {
                        $sub->setMilestoneId($milestone_id);
                        $modified = true;
                    }
                    if ($modified) {
                        $sub->save();
                    }

                    //control date parent whit subtask
                    if ($_POST['control_dates'] == "father") {
                        if ($sub->getStartDate() instanceof DateTimeValue) {
                            if ($task->getStartDate() instanceof DateTimeValue) {
                                if ($task->getStartDate()->getTimestamp() > $sub->getStartDate()->getTimestamp())
                                    $sub->setStartDate($task->getStartDate());
                            }
                        }else {
                            if ($task->getStartDate() instanceof DateTimeValue)
                                $sub->setStartDate($task->getStartDate());
                        }
                        $sub->setUseStartTime($task->getUseStartTime());
                        if ($sub->getDueDate() instanceof DateTimeValue) {
                            if ($task->getDueDate() instanceof DateTimeValue) {
                                if ($task->getDueDate()->getTimestamp() < $sub->getDueDate()->getTimestamp())
                                    $sub->setDueDate($task->getDueDate());
                            }
                        }else {
                            if ($task->getDueDate() instanceof DateTimeValue)
                                $sub->setDueDate($task->getDueDate());
                        }
                        $sub->setUseDueTime($task->getUseDueTime());
                        $sub->save();
                    }
                }

                $task->resetIsRead();

                $log_info = '';
                if ($send_edit == true) {
                    $log_info = $task->getAssignedToContactId();
                } else if ($send_edit == false) {
                    $task->setAssignedBy(logged_user());
                    $task->save();
                }

                if ($task instanceof ProjectTask) {
                    $generated_count = $this->repetitive_task($task, array());
                    if ($generated_count > 0) {
                    	$_REQUEST['reload'] = true;
                    }
                }

				$reload_current_panel = false;

                if (isset($_POST['type_related'])) {
                    if ($_POST['type_related'] == "all" || $_POST['type_related'] == "news") {
                        $task_data['members'] = $task->getMemberIds();

                        $task_data['previous_sd'] = $previous_start_date;
                        $task_data['previous_dd'] = $previous_due_date;

                        $task_data['new_sd'] = $task_data['start_date'];
                        $task_data['new_dd'] = $task_data['due_date'];

                        foreach ($task_data as $k => &$v) {
                            if (str_starts_with($k, "repeat_") || $k == "occurance_jump")
                                unset($task_data[$k]);
                        }

                        //apply change to related tasks
                        $modified_task_ids = $this->repetitive_tasks_related($task, "edit", $_POST['type_related'], $task_data);

                        if (count($modified_task_ids) > 0) {
							// send task data to update in the interface only if they are less than 20, otherwise reload the panel 
							if (count($modified_task_ids) <= 20) {
								$mtdata = array();
								$modified_tasks = ProjectTasks::instance()->findAll(array('conditions' => "id IN (" . implode(',', $modified_task_ids) . ")"));
								foreach ($modified_tasks as $mtask) {
									$mtdata[] = $mtask->getArrayInfo();
								}
								if (count($mtdata) > 0) {
									evt_add('update tasks in list', array('tasks' => $mtdata));
								}
							} else {
								// reload the panel if there are too much tasks to update
								$reload_current_panel = true;
							}
                        }
                    }
                }

                
                // Save the subtasks added/edited in the multi assignment section of the form
                if (config_option('multi_assignment') && Plugins::instance()->isActivePlugin('crpm')) {
                	$subtasks = array_var($_POST, 'multi_assignment');
                	Hook::fire('save_subtasks', array(
                		'task' => $task,
                		'is_new' => false,
                		// the subtask rows must not keep their own value in a dimension this save
                		// changed and that is configured to be always applied to the subtasks
                		'changed_dimension_ids' => $changed_dimension_ids,
                	), $subtasks);
                }
                

                //for calculate member status we save de task again after the object have the members
                $task->save();

                // save subtasks added in 'subtasks' tab
                $sub_tasks_to_log = $this->saveSubtasks($task, array_var($task_data, 'subtasks'), $member_ids);
                DB::commit();

                foreach ($sub_tasks_to_log['add'] as $st_to_log) {
                    ApplicationLogs::createLog($st_to_log, ApplicationLogs::ACTION_ADD);
                }
                foreach ($sub_tasks_to_log['edit'] as $st_to_log) {
                    ApplicationLogs::createLog($st_to_log, ApplicationLogs::ACTION_EDIT);
                }
                foreach ($sub_tasks_to_log['trash'] as $st_to_log) {
                    ApplicationLogs::createLog($st_to_log, ApplicationLogs::ACTION_TRASH);
                }


                //Send Template task to view
                if ($task instanceof TemplateTask) {
                    $objectId = $task->getObjectId();
                    $id = $task->getId();
                    $objectTypeName = $task->getObjectTypeName();
                    $objectName = $task->getObjectName();
                    $manager = get_class($task->manager());
                    $milestoneId = $task instanceof TemplateTask ? $task->getMilestoneId() : '0';
                    $subTasks = $task->getSubTasks();
                    $parentId = $task->getParentId();
                    $ico = "ico-task";
                    $action = "edit";
                    $object = TemplateController::prepareObject($objectId, $id, $objectName, $objectTypeName, $manager, $action, $milestoneId, $subTasks, $parentId, $ico, $task->getObjectTypeId(), $task->isRepetitive());

                    $template_task_data = array('object' => $object);

                    if (array_var($_REQUEST, 'additional_tt_params')) {
                        $additional_tt_params = json_decode(str_replace("'", '"', array_var($_REQUEST, 'additional_tt_params')), true);
                        foreach ($additional_tt_params as $k => $v)
                            $template_task_data[$k] = $v;
                    }

                    if (!array_var($_REQUEST, 'modal')) {
                        evt_add("template object added", $template_task_data);
                    }
                }

                $exclude_from_notification = array();
                try {
                    // notify asignee
                    if (array_var($task_data, 'send_notification') && ($task->getAssignedToContactId() != $task->getAssignedById())) {
                        $new_owner = $task->getAssignedTo();
                        if ($new_owner instanceof Contact) {
                            $exclude_from_notification[$task->getAssignedToContactId()] = $task->getAssignedToContactId();
                            Notifier::taskAssigned($task);
                        } // if
                    } // if
                    // notify assignee of new subtasks and subtasks that changed its assigned user.
                    foreach ($sub_tasks_to_log['assigned'] as $st_to_log) {
                        if ($st_to_log instanceof ProjectTask && $st_to_log->getAssignedToContactId() != $st_to_log->getAssignedById()) {
                            $exclude_from_notification[$st_to_log->getAssignedToContactId()] = $st_to_log->getAssignedToContactId();
                            Notifier::taskAssigned($st_to_log);
                        }
                    }
                } catch (Exception $e) {
                    Logger::log('Error sending notifications for task: ' . $task->getId());
                    Logger::log($e->getMessage());
                    Logger::log($e->getTraceAsString());
                } // try
                //notify subscribers
                $isSilent = true;
                if ((array_var($task_data, 'send_notification_subscribers'))) {
                    $isSilent = false;
                }
                $task->old_content_object = $old_content_object;
                $notify_subscribers = user_config_option("can notify subscribers");
                ApplicationLogs::createLog($task, ApplicationLogs::ACTION_EDIT, false, !$notify_subscribers, true, $log_info, $exclude_from_notification);

                //flash_success(lang('success edit task list', $task->getObjectName()));
                if (array_var($_REQUEST, 'modal')) {
                    if (array_var($_REQUEST, 'reload')) {
                        $reload_current_panel = true;
                    } else {
                        ajx_current("empty");
                        $this->setLayout("json");
                        $this->setTemplate(get_template_path("empty"));

                        // reload task info because plugins may have updated some task info (for example: name prefix)
                        if ($is_template) {
                            $task = TemplateTasks::instance()->findById($task->getId());
                        } else {
                            $task = ProjectTasks::instance()->findById($task->getId());
                        }

                        $params = array('msg' => lang('success edit task list', $task->getObjectName()), 'task' => $task->getArrayInfo(), 'reload' => array_var($_REQUEST, 'reload'));
                        if ($task instanceof TemplateTask) {
                            //$params['msg'] = lang('success edit template', $task->getObjectName());
                            $params['object'] = $template_task_data['object'];
                        }
                        //print_modal_json_response($params, true, array_var($_REQUEST, 'use_ajx'));
                        ajx_extra_data($params);
                    }
                } else {
                    ajx_current("back");
                }

                // if has subtasks and dates were changed, ask the user if the subtasks dates should also be changed
                if ($task instanceof ProjectTask && $task->countOpenSubTasks() > 0) {
                    // check if there was any due date changes
                    $dd_advance_info = null;
                    if ($task->getDueDate() instanceof DateTimeValue && $old_due_date instanceof DateTimeValue && $old_due_date->getTimestamp() != $task->getDueDate()->getTimestamp()) {
                        $dd_to_advance_ts = $task->getDueDate()->getTimestamp() - $old_due_date->getTimestamp();
                        if ($dd_to_advance_ts != 0) {
                            $dd_advance_info = get_time_info($dd_to_advance_ts);
                        }
                    }

                    // check if there was any start date changes
                    $sd_advance_info = null;
                    if ($task->getStartDate() instanceof DateTimeValue && $old_start_date instanceof DateTimeValue && $old_start_date->getTimestamp() != $task->getStartDate()->getTimestamp()) {
                        $sd_to_advance_ts = $task->getStartDate()->getTimestamp() - $old_start_date->getTimestamp();
                        if ($sd_to_advance_ts != 0) {
                            $sd_advance_info = get_time_info($sd_to_advance_ts);
                        }
                    }

                    if ($dd_advance_info != null || $sd_advance_info != null) {
                        evt_add('ask to change subtasks dates', array('dd_diff' => $dd_advance_info, 'sd_diff' => $sd_advance_info, 'task_id' => $task->getId()));
                    }
                }

                // Calculate task financials for previous parent id
                $old_parent_id = $old_content_object->getParentId();
                $task_parent_id = $task->getParentId();
                if($old_parent_id != $task_parent_id){
                    $old_parent_task = ProjectTasks::instance()->findById($old_parent_id);
                    Hook::fire('calculate_estimated_and_executed_financials', $params, $old_parent_task);
                }

				// reload all the task parents in the list
				$this->reload_task_parents_in_list($task);

				if ($reload_current_panel) {
					evt_add("reload current panel");
				}

            } catch (Exception $e) {
                DB::rollback();
                if (array_var($_REQUEST, 'modal')) {
                    $this->setLayout("json");
                    $this->setTemplate(get_template_path("empty"));
                    print_modal_json_response(array('errorCode' => 1, 'errorMessage' => $e->getMessage(), 'showMessage' => 1), true, true);
                } else {
                    flash_error($e->getMessage());
                }
                ajx_current("empty");
            } // try
        } // if
    }
	// edit_task

	/**
	 * Reloads the parents of a task in the task list
	 *
	 * @param ProjectTask $task The task to reload its parents
	 * @return void
	 */
	private function reload_task_parents_in_list($task)
	{
		// Get all the parents of the task and get the data to send to the event
		$all_parents = $task->getAllParents();
		$parents_data = array();
		foreach ($all_parents as $parent) {
			$parents_data[] = $parent->getArrayInfo();
		}

		// Add an event to update the tasks in list
		if (count($parents_data) > 0) {
			evt_add('update tasks in list', array('tasks' => $parents_data));
		}
	}


    function updateLastTaskRepetitive($last_repetitive_task, $task) {
        $last_repetitive_task->setRepeatForever($task->getRepeatForever());
        $last_repetitive_task->setRepeatEnd($task->getRepeatEnd());
        $last_repetitive_task->setRepeatNum($task->getRepeatNum());
        $last_repetitive_task->setRepeatD($task->getRepeatD());
        $last_repetitive_task->setRepeatM($task->getRepeatM());
        $last_repetitive_task->setRepeatY($task->getRepeatY());
        $last_repetitive_task->setRepeatBy($task->getRepeatBy());
        $last_repetitive_task->save();
    }

    function resetRepeatProperties(&$task) {
        $task->setRepeatForever(0);
        $task->setRepeatEnd(EMPTY_DATETIME);
        $task->setRepeatNum(0);
        $task->setRepeatD(0);
        $task->setRepeatM(0);
        $task->setRepeatY(0);
        $task->setRepeatBy("");
    }

    function advance_subtasks_dates() {
        ajx_current("empty");

        $task = ProjectTasks::instance()->findById(array_var($_REQUEST, 'task_id'));
        if ($task instanceof ProjectTask && (array_var($_REQUEST, 'sd_diff') || array_var($_REQUEST, 'dd_diff'))) {

            $sd_diff = null;
            if (array_var($_REQUEST, 'sd_diff')) {
                $sd_diff = json_decode(array_var($_REQUEST, 'sd_diff'), true);
            }
            $dd_diff = null;
            if (array_var($_REQUEST, 'dd_diff')) {
                $dd_diff = json_decode(array_var($_REQUEST, 'dd_diff'), true);
            }

            $subtasks = $task->getOpenSubTasks();

            try {
                DB::beginWork();
                foreach ($subtasks as $subt) {/* @var $subt ProjectTask */
                    $modified = false;

                    if (is_array($dd_diff) && $subt->getDueDate() instanceof DateTimeValue) {
                        $seconds = array_var($dd_diff, 'days') * (60 * 60 * 24) + array_var($dd_diff, 'hours') * (60 * 60) + array_var($dd_diff, 'mins') * (60);
                        $seconds = array_var($dd_diff, 'sign', 1) * $seconds;
                        $new_dd = $subt->getDueDate()->advance($seconds, false);
                        $subt->setDueDate($new_dd);
                        $modified = true;
                    }

                    if (is_array($sd_diff) && $subt->getStartDate() instanceof DateTimeValue) {
                        $seconds = array_var($sd_diff, 'days') * (60 * 60 * 24) + array_var($sd_diff, 'hours') * (60 * 60) + array_var($sd_diff, 'mins') * (60);
                        $seconds = array_var($sd_diff, 'sign', 1) * $seconds;
                        $new_sd = $subt->getStartDate()->advance($seconds, false);
                        $subt->setStartDate($new_sd);
                        $modified = true;
                    }
                    if ($modified) {
                        $subt->save();
                    }
                }
                DB::commit();

                flash_success('success update subtasks dates');
                ajx_current("reload");
            } catch (Exception $e) {
                DB::rollback();
                flash_error($e->getMessage());
            }
        }
    }

    /**
     * Delete task
     *
     * @access public
     * @param void
     * @return null
     */
    function delete_task() {
        if (logged_user()->isGuest()) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }
        ajx_current("empty");
        $project = active_or_personal_project();
        $task = ProjectTasks::instance()->findById(get_id());
        if (!($task instanceof ProjectTask)) {
            flash_error(lang('task dnx'));
            return;
        } // if

        if (!$task->canDelete(logged_user())) {
            flash_error(lang('no access permissions'));
            return;
        } // if

        try {
            DB::beginWork();
            $is_template = $task instanceof TemplateTask;
            $task->trash();
            DB::commit();
            ApplicationLogs::createLog($task, ApplicationLogs::ACTION_TRASH);

            if ($is_template) {
                flash_success(lang('success delete template', $task->getObjectName()));
            } else {
                flash_success(lang('success delete task list', $task->getObjectName()));
            }
            if (array_var($_GET, 'quick', false)) {
                ajx_current('empty');
            } else if (array_var($_GET, 'taskview', false)) {
                ajx_current('reload');
            } else {
                ajx_current('back');
            }
        } catch (Exception $e) {
            DB::rollback();
            flash_error(lang('error delete task list'));
        } // try
    }

// delete_task
    // ---------------------------------------------------
    //  Tasks
    // ---------------------------------------------------

    //function that generate repetiion dates
    function getNextRepetitionDates($task, $opt_rep_day, &$new_st_date, &$new_due_date, $repetition_params = array()) { 
        $new_due_date = null;
        $new_st_date = null;
        $original_st_date = array_var($repetition_params, 'original_st_date');
        $original_due_date = array_var($repetition_params, 'original_due_date');
        $count = array_var($repetition_params, 'count');

        if ($task->getStartDate() instanceof DateTimeValue) {
            $new_st_date = new DateTimeValue($task->getStartDate()->getTimestamp());
        }
        if ($task->getDueDate() instanceof DateTimeValue) {
            $new_due_date = new DateTimeValue($task->getDueDate()->getTimestamp());
        }
        if ($task->getRepeatD() > 0) {
            if ($new_st_date instanceof DateTimeValue) {
                $new_st_date = $new_st_date->add('d', $task->getRepeatD());
            }
            if ($new_due_date instanceof DateTimeValue) {
                $new_due_date = $new_due_date->add('d', $task->getRepeatD());
            }
        } else if ($task->getRepeatM() > 0) {
            if ($new_st_date instanceof DateTimeValue) {
                $new_st_date = $new_st_date->add('M', $task->getRepeatM());
            }
            if ($new_due_date instanceof DateTimeValue) {
                $new_due_date = $new_due_date->add('M', $task->getRepeatM());
            }  
        } else if ($task->getRepeatY() > 0) {
            if ($new_st_date instanceof DateTimeValue) {
                $new_st_date = $new_st_date->add('y', $task->getRepeatY());
            }
            if ($new_due_date instanceof DateTimeValue) {
                $new_due_date = $new_due_date->add('y', $task->getRepeatY());
            }
        }

        $correct_the_days = true;
        Hook::fire('check_working_days_to_correct_repetition', array('task' => $task), $correct_the_days);
        if ($correct_the_days) {
            $new_st_date = $this->correct_days_task_repetitive($new_st_date);
            $new_due_date = $this->correct_days_task_repetitive($new_due_date);
        }

        return array('st' => $new_st_date, 'due' => $new_due_date);
    }

    function generate_new_repetitive_instance($task = null) {
        $use_transaction = false;
        if (is_null($task)) {
        	ajx_current("empty");
        	$use_transaction = true;
        	$task = ProjectTasks::instance()->findById(get_id());
        }
        if (!($task instanceof ProjectTask)) {
            flash_error(lang('task dnx'));
            return;
        } // if

        if (!$task->isRepetitive()) {
            if ($use_transaction) {
            	flash_error(lang('task not repetitive'));
            }
            return;
        }

        $this->getNextRepetitionDates($task, array(), $new_st_date, $new_due_date);

        $daystoadd = 0;
        $params = array('task' => $task, 'new_st_date' => $new_st_date, 'new_due_date' => $new_due_date);
        Hook::fire('check_valid_repetition_date_days_add', $params, $daystoadd);

        if ($daystoadd > 0) {
            if ($new_st_date)
                $new_st_date->add('d', $daystoadd);
            if ($new_due_date)
                $new_due_date->add('d', $daystoadd);
        }

        // if this is the last task of the repetetition, do not generate a new instance
        if ($task->getRepeatNum() > 0) {
            $task->setRepeatNum($task->getRepeatNum() - 1);
            if ($task->getRepeatNum() == 0) {
                flash_error(lang('task cannot be instantiated more times'));
                return;
            }
        }
        if ($task->getRepeatEnd() instanceof DateTimeValue) {
            if ($task->getRepeatBy() == 'start_date' && $new_st_date > $task->getRepeatEnd() ||
                    $task->getRepeatBy() == 'due_date' && $new_due_date > $task->getRepeatEnd()) {
                flash_error(lang('task cannot be instantiated more times'));
                return;
            }
        }
        try {

            // generate new pending task
            $new_task = $task->cloneTask($new_st_date, $new_due_date);
            $task->clearRepeatOptions();
            foreach ($new_task->getAllSubTasks() as $subt) {
                $subt->setCompletedById(0);
                $subt->setCompletedOn(EMPTY_DATETIME);
                $subt->save();
            }

            if ($use_transaction) {
            	DB::beginWork();
            }

            $new_task->save();
            $task->save();

            if ($use_transaction) {
	            DB::commit();
	            flash_success(lang("new task repetition generated"));
            }

            ajx_current("back");
        } catch (Exception $e) {
        	if ($use_transaction) {
            	DB::rollback();
	            flash_error($e->getMessage());
        	}
        }
        return $new_task;
    }

    /**
     * Complete task
     *
     * @access public
     * @param void
     * @return null
     */
    function complete_task() { 
        $options = array_var($_GET, 'options');
        if (logged_user()->isGuest()) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }

        ajx_current("empty");
        $task = ProjectTasks::instance()->findById(get_id());
        if (!($task instanceof ProjectTask)) {
            flash_error(lang('task dnx'));
            return;
        } // if
        // don't complete the same task twice
        if ($task->getCompletedById() > 0) {
            ajx_current("empty");
            return;
        }

        if (!$task->canEdit(logged_user()) && $task->getAssignedTo() != logged_user()) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }
        //	
        if (!$task->canChangeStatus(logged_user())) {
            flash_error(lang('no access permissions'));
            return;
        } // if

        try {
        	// to use when saving the application log
        	$old_content_object = $task->generateOldContentObjectData();
        	
            $reload_view = false;
            DB::beginWork();

            $result = $task->completeTask();
            $log_info = $result['log_info'];
            $new_task = $result['new_task'];

            DB::commit();
            // reload task's object new values
            $task = ProjectTasks::instance()->findById($task->getId(), true);
            $task->old_content_object = $old_content_object;
            
			if ($result['save_log']) {
            	ApplicationLogs::createLog($task, ApplicationLogs::ACTION_CLOSE, false, false, true, substr($log_info, 0, -1));
			}
            flash_success(lang('success complete task'));

            $pending_subtasks = 0;
            $subt_info = array();
            foreach ($task->getAllSubTasks() as $sub) {
                $subt_info[] = $sub->getArrayInfo();
                if ($sub->getCompletedById() == 0)
                    $pending_subtasks++;
            }
            if ($pending_subtasks > 0) {
                evt_add('ask to complete subtasks', array('parent_id' => $task->getId()));
            }

            $more_tasks = array();
            if (isset($new_task) && $new_task instanceof ProjectTask) {
                $more_tasks[] = $new_task->getArrayInfo();
            }

            Timeslots::instance()->clearTimeslotsCache($task->getId());
            ajx_extra_data(array("task" => $task->getArrayInfo(), 'subtasks' => $subt_info, 'more_tasks' => $more_tasks));

            if (array_var($_GET, 'quick', false) && !$reload_view) {
                ajx_current("empty");
            } else {
                ajx_current("reload");
            }
        } catch (Exception $e) {
            DB::rollback();
            flash_error($e->getMessage());
        } // try
    }

// complete_task

    function complete_subtasks() {

        ajx_current("empty");
        $task = ProjectTasks::instance()->findById(get_id());
        if (!($task instanceof ProjectTask)) {
            flash_error(lang('task dnx'));
            return;
        }

        if (!$task->canEdit(logged_user()) && $task->getAssignedTo() != logged_user()) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }

        try {
            DB::beginWork();

            $completed_tasks = array();
            $log_info = array();
            $subtasks = $task->getAllSubTasks();

            // all subtasks must be completed
            $options = array('ignore_task_dependencies' => true);

            foreach ($subtasks as $sub) {
                if ($sub->getCompletedById() == 0 && $sub->canChangeStatus(logged_user())) {
                	$sub_result = $sub->completeTask($options);
					if ($sub_result['save_log']) {
						$log_info[$sub->getId()] = $sub_result['log_info'];
						$completed_tasks[] = $sub;
					}
                }
            }

            DB::commit();
            flash_success(lang('success complete subtasks of', $task->getObjectName()));

            $tasks_info = array();
            foreach ($completed_tasks as $sub) {
                if (isset($log_info[$sub->getId()])) {
                    $linfo = array_var($log_info, $sub->getId(), '');
                    ApplicationLogs::createLog($sub, ApplicationLogs::ACTION_CLOSE, false, true, true, substr($linfo, 0, -1));
                }
                $tasks_info[] = $sub->getArrayInfo();
            }

            ajx_extra_data(array("tasks" => $tasks_info));
        } catch (Exception $e) {
            DB::rollback();
            flash_error($e->getMessage());
        }
    }

    /**
     * Reopen completed task
     *
     * @access public
     * @param void
     * @return null
     */
    function open_task() {
        if (logged_user()->isGuest()) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }
        ajx_current("empty");
        $task = ProjectTasks::instance()->findById(get_id());
        if (!($task instanceof ProjectTask)) {
            flash_error(lang('task dnx'));
            return;
        } // if
        // don't open the same task twice
        if ($task->getCompletedById() == 0) {
            ajx_current("empty");
            return;
        }

        if (!$task->canChangeStatus(logged_user())) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        } // if

        try {
        	// to use when saving the application log
        	$old_content_object = $task->generateOldContentObjectData();
        	
            DB::beginWork();
            $log_info = $task->openTask();

            /* FIXME $opened_tasks = array();
              $parent = $task->getParent();
              while ($parent instanceof ProjectTask && $parent->isCompleted()) {
              $parent->openTask();
              $opened_tasks[] = $parent->getId();
              $milestone = ProjectMilestones::instance()->findById($parent->getMilestoneId());
              if ($milestone instanceof ProjectMilestones && $milestone->isCompleted()) {
              $milestone->setCompletedOn(EMPTY_DATETIME);
              ajx_extra_data(array("openedMilestone" => $milestone->getId()));
              }
              $parent = $parent->getParent();
              }
              ajx_extra_data(array("openedTasks" => $opened_tasks)); */

            //Already called in openTask
            //ApplicationLogs::createLog($task, ApplicationLogs::ACTION_OPEN);
            DB::commit();
            ApplicationLogs::createLog($task, ApplicationLogs::ACTION_OPEN, false, false, true, substr($log_info, 0, -1));
            flash_success(lang('success open task'));

            //$redirect_to = array_var($_GET, 'redirect_to', false);
            if (array_var($_GET, 'quick', false)) {
                ajx_current("empty");
                ajx_extra_data(array("task" => $task->getArrayInfo()));
            } else {
                ajx_current("reload");
            }
        } catch (Exception $e) {
            DB::rollback();
            flash_error(lang('error open task'));
        } // try
    }

// open_task

    /**
     * Create a new template
     *
     */
    function new_template() {
        if (logged_user()->isGuest()) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }

        $notAllowedMember = '';
        if (!ProjectTask::canAdd(logged_user(), active_context(), $notAllowedMember)) {
            flash_error(get_can_add_error_message($notAllowedMember, lang('tasks')));
            ajx_current("empty");
            return;
        } // if


        $id = get_id();
        $task = ProjectTasks::instance()->findById($id);
        if (!$task instanceof ProjectTask) {
            $task_data = array('is_template' => true);
        } else {
            $task_data = array(
                'milestone_id' => $task->getMilestoneId(),
                'title' => $task->getObjectName(),
                'assigned_to' => $task->getAssignedToContactId(),
                'parent_id' => $task->getParentId(),
                'priority' => $task->getPriority(),
                'time_estimate' => $task->getTimeEstimate(),
                'text' => $task->getText(),
                'is_template' => true,
                'copyId' => $task->getId(),
            ); // array
            if ($task->getStartDate() instanceof DateTimeValue) {
                $task_data['start_date'] = $task->getStartDate()->getTimestamp();
            }
            if ($task->getDueDate() instanceof DateTimeValue) {
                $task_data['due_date'] = $task->getDueDate()->getTimestamp();
            }
        }

        $task = new ProjectTask();
        tpl_assign('task_data', $task_data);
        tpl_assign('task', $task);
        tpl_assign('can_manage_repetitive_properties_of_tasks', SystemPermissions::userHasSystemPermission(logged_user(), 'can_manage_repetitive_properties_of_tasks'));
        $this->setTemplate("add_task");
    }

// new_template

    function allowed_users_to_assign() {

        $members = array();
        $member_ids = explode(',', array_var($_GET, 'member_ids'));
        if (count($member_ids) > 0) {
            $tmp_members = Members::instance()->findAll(array('conditions' => 'id IN (' . implode(',', $member_ids) . ')'));
            foreach ($tmp_members as $m) {
                if ($m->getDimension()->getIsManageable())
                    $members[] = $m;
            }
        }

        if (count($members) == 0) {
            $context_plain = array_var($_GET, 'context');
            $context = null;
            if (!is_null($context_plain))
                $context = build_context_array($context_plain);
        } else {
            $context = $members;
        }

        $for_template_var = array_var($_GET, 'for_template_var');

        $comp_array = allowed_users_to_assign($context, !$for_template_var, true, true);
        $object = array(
            "companies" => $comp_array
        );

        Hook::fire('modify_allowed_users_to_assign', array('params' => array_var($_REQUEST, 'extra_params')), $object);

        if (count($comp_array) == 1 && count($comp_array[0]['users']) == 1 && $comp_array[0]['users'][0]['id'] == logged_user()->getId()) {
            $object['only_me'] = "1";
        }

        ajx_extra_data($object);
        ajx_current("empty");

        return $object;
    }

// allowed_users_to_assign

    function change_start_due_date() {
        $task = ProjectTasks::instance()->findById(get_id());
        if (!$task->canEdit(logged_user())) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }

        // to use when saving the application log
        $old_content_object = $task->generateOldContentObjectData();
        
        $tochange = array_var($_GET, 'tochange', '');

        $conserve_times = array_var($_GET, 'conserve_times', 0);

        if (($tochange == 'both' || $tochange == 'due') && $task->getDueDate() instanceof DateTimeValue) {
            $old_due_date = $task->getDueDate(); //gmt 0

            $year = array_var($_GET, 'year', $task->getDueDate()->getYear());
            $month = array_var($_GET, 'month', $task->getDueDate()->getMonth());
            $day = array_var($_GET, 'day', $task->getDueDate()->getDay());
            $hour = array_var($_GET, 'hour', $task->getDueDate()->getHour());
            $minute = array_var($_GET, 'min', $task->getDueDate()->getMinute());



            if ($conserve_times) {
                $old_due_date->advance($task->getTimezoneValue());
                $hour = $old_due_date->getHour();
                $minute = $old_due_date->getMinute();

                $new_date = new DateTimeValue(mktime($hour, $minute, 0, $month, $day, $year));

                $new_date->advance($task->getTimezoneValue() * -1); //gmt 0
            } else {
                $new_date = new DateTimeValue(mktime($hour, $minute, 0, $month, $day, $year));
                if (isset($_GET['hour']) && isset($_GET['min'])) {
                    $new_date->advance($task->getTimezoneValue() * -1);
                }
            }

            $task->setDueDate($new_date);
        }
        if (($tochange == 'both' || $tochange == 'start') && $task->getStartDate() instanceof DateTimeValue) {
            $old_start_date = $task->getStartDate(); //gmt 0

            $year = array_var($_GET, 'year', $task->getStartDate()->getYear());
            $month = array_var($_GET, 'month', $task->getStartDate()->getMonth());
            $day = array_var($_GET, 'day', $task->getStartDate()->getDay());
            $hour = array_var($_GET, 'hour', $task->getStartDate()->getHour());
            $minute = array_var($_GET, 'min', $task->getStartDate()->getMinute());

            if ($conserve_times) {
                $old_start_date->advance($task->getTimezoneValue());
                $hour = $old_start_date->getHour();
                $minute = $old_start_date->getMinute();

                $new_date = new DateTimeValue(mktime($hour, $minute, 0, $month, $day, $year));

                $new_date->advance($task->getTimezoneValue() * -1); //gmt 0
            } else {
                $new_date = new DateTimeValue(mktime($hour, $minute, 0, $month, $day, $year));
                if (isset($_GET['hour']) && isset($_GET['min'])) {
                    $new_date->advance($task->getTimezoneValue() * -1);
                }
            }

            $task->setStartDate($new_date);
        }

        try {
            DB::beginWork();
            $task->save();
            DB::commit();
            
            ApplicationLogs::createLog($task, ApplicationLogs::ACTION_EDIT, false, false, true);
            
        } catch (Exception $e) {
            DB::rollback();
            flash_error(lang('error change date'));
        } // try
        ajx_current("empty");
    }

    private function getRepeatOptions($task, &$occ, &$rsel1, &$rsel2, &$rsel3, &$rnum, &$rend, &$rjump) {
        //Repeating options
        $rsel1 = false;
        $rsel2 = false;
        $rsel3 = false;
        $rend = null;
        $rnum = null;
        $occ = 1;
        if ($task->getRepeatD() > 0) {
            $occ = 2;
            $rjump = $task->getRepeatD();
        }
        if ($task->getRepeatD() > 0 AND $task->getRepeatD() % 7 == 0) {
            $occ = 3;
            $rjump = $task->getRepeatD() / 7;
        }
        if ($task->getRepeatM() > 0) {
            $occ = 4;
            $rjump = $task->getRepeatM();
        }
        if ($task->getRepeatY() > 0) {
            $occ = 5;
            $rjump = $task->getRepeatY();
        }
        if ($task->getRepeatEnd())
            $rend = $task->getRepeatEnd();
        if ($task->getRepeatNum() > 0)
            $rnum = $task->getRepeatNum();
        if (!isset($rjump) || !is_numeric($rjump))
            $rjump = 1;
        // decide which repeat type it is
        if ($task->getRepeatForever())
            $rsel1 = true; //forever
        else if (isset($rnum) AND $rnum > 0)
            $rsel2 = true; //repeat n-times
        else if (isset($rend) AND $rend instanceof DateTimeValue)
            $rsel3 = true; //repeat until
    }

    private function setRepeatOptions(&$task_data) {

		// don't process repetitive options it they are not present in the task's data
		// to avoid overriding the repetition options defined in the original task if the user doesn't have permissions to edit rep. options.
		if (!isset($task_data['repeat_option'])) {
			return;
		}

        // repeat options
        $repeat_d = 0;
        $repeat_m = 0;
        $repeat_y = 0;
        $repeat_h = 0;
        $rend = '';
        $forever = 0;
        $jump = array_var($task_data, 'occurance_jump');

        $rnum = "";
        
        if (array_var($task_data, 'repeat_option') == 1) {
            $forever = 1; 
        } elseif (array_var($task_data, 'repeat_option') == 2) {
            $rnum = array_var($task_data, 'repeat_num');
            if($rnum == '') return lang('please provide input for repeat times');
            if (isset($rnum) && $rnum) {
                if (!is_numeric($rnum) || $rnum < 1 || $rnum > 1000)
                    throw new Exception(lang('repeat x times must be a valid number between 1 and 1000'));
            }
        } elseif (array_var($task_data, 'repeat_option') == 3) {
            $rend = getDateValue(array_var($task_data, 'repeat_end'));
            if(!$rend instanceof DateTimeValue) return lang('please provide date for repeat until');
        }
       
        if (isset($jump) && $jump) {
            if (!is_numeric($jump) || $jump < 1 || $jump > 1000)
                throw new Exception(lang('repeat period must be a valid number between 1 and 1000'));
        } else {
            $occurrance = array_var($task_data, 'occurance');
            if ($occurrance && $occurrance != 1)
                return lang('repeat period must be a valid number between 1 and 1000');
        }

        // check for repeating options
        // 1=repeat once, 2=repeat daily, 3=weekly, 4=monthy, 5=yearly, 6=holiday repeating
        $oend = null;
        switch (array_var($task_data, 'occurance')) {
            case "1":
                $forever = 0;
                $task_data['repeat_d'] = 0;
                $task_data['repeat_m'] = 0;
                $task_data['repeat_y'] = 0;
                $rnum = 0;
                $task_data['repeat_by'] = '';
                break;
            case "2":
                $task_data['repeat_d'] = $jump;
                $task_data['repeat_m'] = 0;
                $task_data['repeat_y'] = 0;
                if (isset($forever) && $forever == 1)
                    $oend = null;
                else
                    $oend = $rend;
                break;
            case "3":
                $task_data['repeat_d'] = 7 * $jump;
                $task_data['repeat_m'] = 0;
                $task_data['repeat_y'] = 0;
                if (isset($forever) && $forever == 1)
                    $oend = null;
                else
                    $oend = $rend;
                break;
            case "4":
                $task_data['repeat_m'] = $jump;
                $task_data['repeat_d'] = 0;
                $task_data['repeat_y'] = 0;
                if (isset($forever) && $forever == 1)
                    $oend = null;
                else
                    $oend = $rend;
                break;
            case "5":
                $task_data['repeat_y'] = $jump;
                $task_data['repeat_d'] = 0;
                $task_data['repeat_m'] = 0;
                if (isset($forever) && $forever == 1)
                    $oend = null;
                else
                    $oend = $rend;
                break;
            default: break;
        }
        $task_data['repeat_num'] = $rnum;
        $task_data['repeat_forever'] = $forever;
        $task_data['repeat_end'] = $oend;

        if (($task_data['repeat_num'] || $task_data['repeat_forever'] || $task_data['repeat_end']) && !$task_data['is_template']) {
            if ($task_data['repeat_by'] == 'start_date' && !$task_data['start_date'] instanceof DateTimeValue) {
                return lang('to repeat by start date you must specify task start date');
            }
            if ($task_data['repeat_by'] == 'due_date' && !$task_data['due_date'] instanceof DateTimeValue) {
                return lang('to repeat by due date you must specify task due date');
            }
        }
        return null;
    }


    /**
     * Generates the repetitive instances of a task
     * @param ProjectTask $task: Task to replicate
     * @param array $opt_rep_day: days options array
     * @param DateTimeValue $forced_repeat_end: if defined then the last repetition generated won't be after this date
     */
    function repetitive_task($task, $opt_rep_day, $forced_repeat_end = null) {
        $generated_count = 0;

        $working_days_only = 1; // True
        $move_direction = $task->getMoveDirectionNonWorkingDays() ? $task->getMoveDirectionNonWorkingDays() : 'advance';
        // Get template ID for the repetitive task
        $template_id = $task->getColumnValue('from_template_id');
        // Use template data, if tasks created by template
        if($template_id){
            // Get template
            $template = COTemplates::instance()->findById($template_id);
            
            if ($template instanceof COTemplate) {
	            // Get data form  use_only_working_days column for the template, expecting either 1 or 0
	            $working_days_only = $template->getColumnValue('use_only_working_days');
	            // Get data from nw_days_todo_action column for the template, expecting "advance" or "move_back"
	            $move_direction = $template->getColumnValue('nw_days_todo_action');
            }
            
            // check if due or start dates depends on any template parameter, if so then use the parameter as the original date
            $original_dates = find_original_dates_for_template_repetitive_task($task);
            if (array_var($original_dates, 'original_due_date') instanceof DateTimeValue) {
            	$original_due_date = array_var($original_dates, 'original_due_date');
            }
            if (array_var($original_dates, 'original_st_date') instanceof DateTimeValue) {
            	$original_st_date = array_var($original_dates, 'original_st_date');
            }
            if($task->getRepeatM() && $task->getOriginalTaskId() > 0){
                $row = DB::executeOne("
                    SELECT count(distinct(".$task->getRepeatBy().")) as 'count'
                    FROM ".TABLE_PREFIX."project_tasks 
                    WHERE original_task_id=".$task->getOriginalTaskId().";
                ");
                $generated_count = $row['count'];
            }
            
        }
        if ($task->isRepetitive() && (!$task->getRepeatForever() || $forced_repeat_end instanceof DateTimeValue )) {
            $last_task = null;
            if ($task->getRepeatNum() > 0) {

            	if (!isset($original_st_date)) {
	                if ($task->getStartDate() instanceof DateTimeValue){
	                    $original_st_date = $task->getStartDate();
	                } else {
	                    $original_st_date = NULL;
	                }
            	}
            	if (!isset($original_due_date)) {
	                if ($task->getDueDate() instanceof DateTimeValue){
	                    $original_due_date = $task->getDueDate();
	                } else {
	                    $original_due_date = NULL;
	                }
            	}
                $repetition_params = array(
                    'original_st_date' => $original_st_date,
                    'original_due_date' => $original_due_date
                );
                $task->setRepeatNum($task->getRepeatNum() - 1);
                while ($task->getRepeatNum() > 0) {
                    $repetition_params['count'] = $generated_count;
                    $this->getNextRepetitionDates($task, $opt_rep_day, $new_st_date, $new_due_date, $repetition_params);

                    if($working_days_only == 1) {
                        $daystoadd = 0;
                        $params = array('task' => $task, 'new_st_date' => $new_st_date, 'new_due_date' => $new_due_date, 'move_direction' => $move_direction);
                        Hook::fire('check_valid_repetition_date_days_add', $params, $daystoadd);
                        if ($daystoadd != 0) {
                            if ($new_st_date)
                                $new_st_date->add('d', $daystoadd);
                            if ($new_due_date)
                                $new_due_date->add('d', $daystoadd);
                        }
                    }

                    $task->setRepeatNum($task->getRepeatNum() - 1);

                    // generate completed task
                    $last_task = $task->cloneTask($new_st_date, $new_due_date, true, false, 0, $generated_count);
                    // set next values for repetetive task
                    if ($task->getStartDate() instanceof DateTimeValue)
                        $task->setStartDate($new_st_date);
                    if ($task->getDueDate() instanceof DateTimeValue)
                        $task->setDueDate($new_due_date);
                    foreach ($task->getAllSubTasks() as $subt) {
                        $subt->setCompletedById(0);
                        $subt->setCompletedOn(EMPTY_DATETIME);
                        $subt->save();
                    }
                    $task->save();

                    $generated_count++;
                }
              
                if (isset($original_due_date))
                    $task->setDueDate($original_due_date);
                if (isset($original_st_date))
                    $task->setStartDate($original_st_date);
                $task->save();
          } elseif ($task->getRepeatForever() == 0 || $forced_repeat_end instanceof DateTimeValue) {
                if ($forced_repeat_end instanceof DateTimeValue) {
                    $task_end = $forced_repeat_end;
                } else {
                    $task_end = $task->getRepeatEnd();
                }
                
                $new_st_date = "";
                $new_due_date = "";

                // Safe original due date in the variable
                if (!isset($original_due_date)) {
	                if ($task->getDueDate() instanceof DateTimeValue) {
	                    $original_due_date = new DateTimeValue($task->getDueDate()->getTimestamp());
	                } else {
	                    $original_due_date = NULL;
	                }
                }
                //Safe original start date in the variable
                if (!isset($original_st_date)) {
	                if ($task->getStartDate() instanceof DateTimeValue) {
	                	$original_st_date = new DateTimeValue($task->getStartDate()->getTimestamp());
	                } else {
	                    $original_st_date = NULL;
	                }
                }
                $repetition_params = array(
                    'original_st_date' => $original_st_date,
                    'original_due_date' => $original_due_date
                );
                
                $first_iteration = true;
                while ($task->getRepeatBy() == 'start_date' && ($new_st_date == "" || $new_st_date->getTimestamp() <= $task_end->getTimestamp()) ||
                		$task->getRepeatBy() == 'due_date' && ($new_due_date == "" || $new_due_date->getTimestamp() <= $task_end->getTimestamp())) {
                    $repetition_params['count'] = $generated_count;
                    
                    if ($first_iteration) {
                    	// Generate the first task of the repetition with the original start and due date, no need to calculate repetition dates for the first task
                    	// this is only needed when generating instances for a repetition with fixed end date
                    	if ($task->getRepeatEnd() instanceof DateTimeValue) {
                    		$last_task = $task->cloneTask($task->getStartDate(), $task->getDueDate(), true, false, 0, $generated_count);
	                    	$generated_count++;
                    	}
                    	
                    } else {
                    	// @TODO change getNextRepetiotionDates to return new dates in an array
                    	// $new_dates = $this -> getNextRepetitionDates()
                    	$this->getNextRepetitionDates($task, $opt_rep_day, $new_st_date, $new_due_date, $repetition_params);
                    	
                    	if($working_days_only == 1) {
                    		$daystoadd = 0;
                    		$params = array('task' => $task, 'new_st_date' => $new_st_date, 'new_due_date' => $new_due_date, 'move_direction' => $move_direction);
                    		Hook::fire('check_valid_repetition_date_days_add', $params, $daystoadd);
                    		if ($daystoadd != 0) {
                    			if ($new_st_date)
                    				$new_st_date->add('d', $daystoadd);
                    			if ($new_due_date)
                    				$new_due_date->add('d', $daystoadd);
                    		}
                    	}
                    	
                    	// generate completed task
                    	if ($task->getRepeatBy() == 'start_date' && ($new_st_date == "" || $new_st_date->getTimestamp() <= $task_end->getTimestamp()) ||
                    		$task->getRepeatBy() == 'due_date' && ($new_due_date == "" || $new_due_date->getTimestamp() <= $task_end->getTimestamp())){
                    				
                    		$last_task = $task->cloneTask($new_st_date,$new_due_date,true, false, 0, $generated_count);
                    		// set next values for repetetive task
                    		if ($task->getStartDate() instanceof DateTimeValue ) $task->setStartDate($new_st_date);
                    		if ($task->getDueDate() instanceof DateTimeValue ) $task->setDueDate($new_due_date);
                    		foreach ($task->getAllSubTasks() as $subt) {
                    			$subt->setCompletedById(0);
                  				$subt->setCompletedOn(EMPTY_DATETIME);
                    			$subt->save();
                    		}
                    				
                    		$generated_count++;
                    		
                    	} else {
                    		// check if $task is inside the time period, using the end of day of $task_end
                    		$task_end->endOfDay();
                    		if ($task->getRepeatBy() == 'start_date' && $new_st_date->getTimestamp() <= $task_end->getTimestamp()
                    			|| $task->getRepeatBy() == 'due_date' && $new_due_date->getTimestamp() <= $task_end->getTimestamp()) {
                    			
	                    		// this is the last task, so set their dates to the last caculated dates
	                    		if ($task->getStartDate() instanceof DateTimeValue ) $task->setStartDate($new_st_date);
	                    		if ($task->getDueDate() instanceof DateTimeValue ) $task->setDueDate($new_due_date);
	                    		$task->save();
	                    		
                    		} else {
                    			// delete $last_task, if it is repeated with the last $task instance
                    			if ($last_task instanceof ProjectTask && 
                    				($task->getRepeatBy() == 'due_date' && $task->getDueDate()->getTimestamp() == $last_task->getDueDate()->getTimestamp() ||
                    				$task->getRepeatBy() == 'start_date' && $task->getStartDate()->getTimestamp() == $last_task->getStartDate()->getTimestamp())) {
                    					$last_task->delete(); 
                    			}
                    		}
                    	}
                    }
                    $first_iteration = false;
                    
                }
            }
            // if there are more repetitions to generate then copy repetition settings to the last task
            if ($last_task instanceof ProjectTask && $task->getRepeatForever() && $forced_repeat_end instanceof DateTimeValue) {
                $last_task->setRepeatForever($task->getRepeatForever());
                $last_task->setRepeatEnd($task->getRepeatEnd());
                $last_task->setRepeatNum($task->getRepeatNum());
                $last_task->setRepeatD($task->getRepeatD());
                $last_task->setRepeatM($task->getRepeatM());
                $last_task->setRepeatY($task->getRepeatY());
                $last_task->setRepeatBy($task->getRepeatBy());
                $last_task->save();
                
                // ensure that this task is classified
                $task_object_members = $task->getMembers();
                $last_task->addToMembers($task_object_members);
                Hook::fire ('after_add_to_members', $last_task, $task_object_members);
                $last_task->addToSharingTable();
                
            }
            if ($last_task instanceof ProjectTask){
                $task->setRepeatForever(0);
                $task->setRepeatEnd(EMPTY_DATETIME);
                $task->setRepeatNum(0);
                $task->setRepeatD(0);
                $task->setRepeatM(0);
                $task->setRepeatY(0);
                $task->setRepeatBy("");
                $task->save();
            }
        }
        return $generated_count;
    }

    /**
     * To handle drag and drop in tasks list
     */
    function edit_tasks_attribute() {
        ajx_current("empty");

        $attribute = array_var($_POST, 'attribute');
        $new_value = array_var($_POST, 'new_value');

        $task_ids = json_decode(array_var($_POST, 'task_ids'), true);
        if (is_array($task_ids) && count($task_ids) > 0) {
            $application_logs = array();

            $tasks = ProjectTasks::instance()->findAll(array('conditions' => 'id IN (' . implode(',', $task_ids) . ')'));
            try {

                foreach ($tasks as $task) {
                    /* @var $task ProjectTask */

                    if ($task->canEdit(logged_user())) {
                    	
                    	// to use when saving the application log
                    	$old_content_object = $task->generateOldContentObjectData();
                    	
                        switch ($attribute) {
                            case 'assigned_to':
                                $user = Contacts::instance()->findById($new_value);
                                if ($user instanceof Contact && $user->isUser() && can_task_assignee($user) && $task->getAssignedToContactId() != $user->getId()) {
                                    $task->setAssignedToContactId($user->getId());
                                    $task->setAssignedOn(DateTimeValueLib::now());
                                    $task->setAssignedById(logged_user()->getId());
                                    $task->save();

                                    apply_default_task_subscribers_on_edit($task);

                                    $application_logs[] = array($task, ApplicationLogs::ACTION_EDIT, false, logged_user()->getId() != $user->getId());
                                }
                                break;
                            case 'status':
                                if ($new_value == 1) {
                                    // complete task
                                    $task->setCompletedOn(DateTimeValueLib::now());
                                    $task->setCompletedById(logged_user()->getId());
                                    $application_logs[] = array($task, ApplicationLogs::ACTION_CLOSE);
                                } else {
                                    // reopen task
                                    $task->setCompletedOn(EMPTY_DATETIME);
                                    $task->setCompletedById(0);
                                    $application_logs[] = array($task, ApplicationLogs::ACTION_OPEN);
                                }
                                $task->save();
                                break;
                            case 'priority':
                            case 'milestone':
                                $col = $attribute == 'milestone' ? 'milestone_id' : $attribute;
                                $task->setColumnValue($col, $new_value);
                                $task->save();
                                $application_logs[] = array($task, ApplicationLogs::ACTION_EDIT);
                                break;

                            case 'due_date':
                            case 'start_date':
                                $new_date_value = getDateValue($new_value);
                                $new_date_value = new DateTimeValue($new_date_value->getTimestamp() - $task->getTimezoneValue());

                                $task->setColumnValue($attribute, $new_date_value);
                                $task->save();
                                $application_logs[] = array($task, ApplicationLogs::ACTION_EDIT);

                                break;
                            default:
                                break;
                        }
                    }
                }
            } catch (Exception $e) {
                DB::rollback();
                ajx_current("empty");
                flash_error($e->getMessage());
            }

            foreach ($application_logs as $log) {
                if (count($log) >= 2 && $log[0] instanceof ApplicationDataObject) {
                    call_user_func_array('ApplicationLogs::createLog', $log);
                }
            }
        }
    }

    function repetitive_tasks_related($task, $action, $type_related = "", $task_data = array()) { 
    	
    	// if task is completed, only modify the current task, don't affect the rest of the sequence
    	if ($task->isCompleted()) return array();
    	
        //I find all those related to the task to find out if the original        
        $task_related = ProjectTasks::findByRelated($task->getObjectId());
        if (!$task_related) {
            //is not the original as the original look plus other related
            if ($task->getOriginalTaskId() != "0") {
                $task_related = ProjectTasks::findByTaskAndRelated($task->getObjectId(), $task->getOriginalTaskId());
            }
        }
        if ($task_related) {
            switch ($action) {
                case "edit":
                    $edited_tasks = array();
                    foreach ($task_related as $t_rel) {
                        //if user select option This task and all to come forward
                        if ($type_related == "news") {
                            //compare if the related task is more new that the original for include to update
                            if ($task_data['previous_sd'] <= $t_rel->getStartDate() && $task_data['previous_dd'] <= $t_rel->getDueDate()) {
                                $this->repetitive_task_related_edit($t_rel, $task_data);
                                $edited_tasks[] = $t_rel->getId();
                            }
                        } else {
                            $this->repetitive_task_related_edit($t_rel, $task_data);
                            $edited_tasks[] = $t_rel->getId();
                        }
                    }

                    return $edited_tasks;
                    break;
                case "delete":
                    $delete_task = array();
                    foreach ($task_related as $t_rel) {
                        $task_rel = Objects::findObject($t_rel->getId());
                        if ($type_related == "news") {
                            if ($task->getStartDate() <= $t_rel->getStartDate() && $task->getDueDate() <= $t_rel->getDueDate()) {
                                $delete_task[] = $t_rel->getId();
                                $task_rel->trash();
                            }
                        } else {
                            $delete_task[] = $t_rel->getId();
                            $task_rel->trash();
                        }
                    }
                    return $delete_task;
                    break;
                case "archive":
                    $archive_task = array();
                    foreach ($task_related as $t_rel) {
                        $task_rel = Objects::findObject($t_rel->getId());
                        if ($type_related == "news") {
                            if ($task->getStartDate() <= $t_rel->getStartDate() && $task->getDueDate() <= $t_rel->getDueDate()) {
                                $archive_task[] = $t_rel->getId();
                                $t_rel->archive();
                            }
                        } else {
                            $archive_task[] = $t_rel->getId();
                            $t_rel->archive();
                        }
                    }
                    return $archive_task;
                    break;
            }
        }
    }

    function setCorrectStartAndDueDates($task, &$task_data) {

        if ($task_data['previous_sd'] instanceof DateTimeValue && $task_data['new_sd'] instanceof DateTimeValue) {

            if ($task_data['new_sd']->getTimestamp() > 0) {
                $diff = abs($task_data['previous_sd']->getTimestamp() - $task_data['new_sd']->getTimestamp());

                if ($task_data['previous_sd'] > $task_data['new_sd']) {
                    $processed_date = $task->getStartDate()->getTimestamp() - $diff;
                } else {
                    $processed_date = $task->getStartDate()->getTimestamp() + $diff;
                }

                $datetime_aux = new DateTimeValue($processed_date);

                $task_data['start_date'] = $datetime_aux;
            } else {
                $task_data['start_date'] = null;
            }
        }


        if ($task_data['previous_dd'] instanceof DateTimeValue && $task_data['new_dd'] instanceof DateTimeValue) {

            if ($task_data['new_dd']->getTimestamp() > 0) {

                $diff = abs($task_data['previous_dd']->getTimestamp() - $task_data['new_dd']->getTimestamp());

                if ($task_data['previous_dd'] > $task_data['new_dd']) {
                    $processed_date = $task->getDueDate()->getTimestamp() - $diff;
                } else {
                    $processed_date = $task->getDueDate()->getTimestamp() + $diff;
                }

                $datetime_aux = new DateTimeValue($processed_date);

                $task_data['due_date'] = $datetime_aux;
            } else {
                $task_data['due_date'] = null;
            }
        }
    }

    function repetitive_task_related_edit($task, $task_data) {
        //calculate time changed in original task and apply in related tasks
        $this->setCorrectStartAndDueDates($task, $task_data);

        $task->setFromAttributes($task_data);

        $totalMinutes = ((int)array_var($task_data, 'time_estimate_hours') * 60) + (int)(array_var($task_data, 'time_estimate_minutes'));
        $task->setTimeEstimate($totalMinutes);

        if ($task->getParentId() > 0 && $task->hasChild($task->getParentId())) {
            flash_error(lang('task child of child error'));
            ajx_current("empty");
            return;
        }

        $task->setObjectName(array_var($task_data, 'name'));
        $task->save();

        // dependencies
        if (config_option('use tasks dependencies')) {
            $previous_tasks = array_var($task_data, 'previous');
            if (is_array($previous_tasks)) {
                foreach ($previous_tasks as $ptask) {
                    if ($ptask == $task->getId())
                        continue;
                    $dep = ProjectTaskDependencies::instance()->findById(array('previous_task_id' => $ptask, 'task_id' => $task->getId()));
                    if (!$dep instanceof ProjectTaskDependency) {
                        $dep = new ProjectTaskDependency();
                        $dep->setPreviousTaskId($ptask);
                        $dep->setTaskId($task->getId());
                        $dep->save();
                    }
                }

                $saved_ptasks = ProjectTaskDependencies::instance()->findAll(array('conditions' => 'task_id = ' . $task->getId()));
                foreach ($saved_ptasks as $pdep) {
                    if (!in_array($pdep->getPreviousTaskId(), $previous_tasks))
                        $pdep->delete();
                }
            } else {
                ProjectTaskDependencies::instance()->delete('task_id = ' . $task->getId());
            }
        }

        prepare_task_subscribers_post($task, false);
        $notify_subscribers = user_config_option("can notify subscribers");

		// Copy classification (don't call object controller because it is not necesary and triggers calculations that are not needed at this point)
		$members_to_classify = Members::getMembersById(array_var($task_data, 'members'));
		ObjectMembers::removeObjectFromMembers($task, logged_user(), null);
		ObjectMembers::addObjectToMembers($task->getId(), $members_to_classify);
		
		// add subscribers, linked objects, reminders and custom properties
        $object_controller = new ObjectController();
        $object_controller->add_subscribers($task, null, true, $notify_subscribers);
        $object_controller->link_to_new_object($task);
        $object_controller->add_custom_properties($task);
        $object_controller->add_reminders($task);

        // apply values to subtasks
        $assigned_to = $task->getAssignedToContactId();
        $subtasks = $task->getAllSubTasks();
        $milestone_id = $task->getMilestoneId();
        $apply_ms = array_var($task_data, 'apply_milestone_subtasks');
        $apply_at = array_var($task_data, 'apply_assignee_subtasks', '');
        foreach ($subtasks as $sub) {
            $modified = false;
            if ($apply_at || !($sub->getAssignedToContactId() > 0)) {
                $sub->setAssignedToContactId($assigned_to);
                $modified = true;
            }
            if ($apply_ms) {
                $sub->setMilestoneId($milestone_id);
                $modified = true;
            }
            if ($modified) {
                $sub->save();
            }
        }

        $task->resetIsRead();
        Hook::fire('after_task_repetition_edited', array('task' => $task), $task);
        ApplicationLogs::createLog($task, ApplicationLogs::ACTION_EDIT);
    }

    function check_related_task() {
        ajx_current("empty");
        //I find all those related to the task to find out if the original
        $task_related = ProjectTasks::findByRelated(array_var($_REQUEST, 'related_id'));

        $can_manage_repetitive_properties_of_tasks = SystemPermissions::userHasSystemPermission(logged_user(), 'can_manage_repetitive_properties_of_tasks');

        if ($can_manage_repetitive_properties_of_tasks) {
            if (!$task_related) {

                $task_related = ProjectTasks::instance()->findById(array_var($_REQUEST, 'related_id'));
                //is not the original as the original look plus other related
                if ($task_related->getOriginalTaskId() != "0") {
                    ajx_extra_data(array("status" => true));
                } else {
                    ajx_extra_data(array("status" => false));
                }
            } else {
                ajx_extra_data(array("status" => true));
            }
        } else {
            ajx_extra_data(array("status" => false));
        }
    }

    function correct_days_task_repetitive($date) {
        if ($date != "") {
            $working_days = explode(",", config_option("working_days"));
            if (!in_array(date("w", $date->getTimestamp()), $working_days)) {
                $date = $date->add('d', 1);
                $this->correct_days_task_repetitive($date);
            }
        }
        return $date;
    }

    function change_mark_as_started() {
        if (logged_user()->isGuest()) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }

        if (isset($_GET['id'])) {
            $task = ProjectTasks::instance()->findById($_GET['id']);
        } else {
            $task = ProjectTasks::instance()->findById(get_id());
        }

        if (!($task instanceof ProjectTask)) {
            flash_error(lang('task dnx'));
            return;
        } // if

        if (!$task->canEdit(logged_user())) {
            flash_error(lang('no access permissions'));
            ajx_current("empty");
            return;
        }
        //if


        try {
        	// to use when saving the application log
        	$old_content_object = $task->generateOldContentObjectData();
        	
            DB::beginWork();

            $task->changeMarkAsStarted();

            DB::commit();
            ApplicationLogs::createLog($task, ApplicationLogs::ACTION_EDIT, false, false, true);
            if ($task->getMarkAsStarted()) {
                flash_success(lang('success mark as started task'));
            } else {
                flash_success(lang('success unmark as started task'));
            }

            ajx_extra_data(array("task" => $task->getArrayInfo()));

            if (array_var($_GET, 'quick', false)) {
                ajx_current("empty");
            } else {
                ajx_current("reload");
            }
        } catch (Exception $e) {
            DB::rollback();
            flash_error($e->getMessage());
        } // try
    }
    
    
    
    function render_task_work_performed_summary() { 
    	ajx_current("empty");
    	$html = '';
    	
    	$object = ProjectTasks::instance()->findById(get_id());
    	if ($object instanceof ProjectTask) {
    		tpl_assign('object', $object);
    		tpl_assign('show_timeslot_section', true);
    		$html = tpl_fetch(get_template_path('work_performed', 'task'));
    	}
    	ajx_extra_data(array('html' => $html));
    }


    function render_task_financials_summary() { 
    	ajx_current("empty");
    	$html = '';
    	
    	$object = ProjectTasks::instance()->findById(get_id());
    	if ($object instanceof ProjectTask && Plugins::instance()->isActivePlugin('advanced_billing')) {
    		Env::useHelper('functions', 'advanced_billing');
            $html = get_task_estimated_executed_view_info($object);
    	}
    	ajx_extra_data(array('html' => $html));
    }
    
    
    /**
     * Resets the tasks list filters so it can be reloaded from outside (e.g.: a widget)
     */
    function set_task_list_filters_to_reload() {

    	ajx_current("empty");

    	$status_id = array_var($_REQUEST, 'status_id', '0');

    	set_user_config_option('task panel filter', 'no_filter', logged_user()->getId());
    	set_user_config_option('task panel status', $status_id, logged_user()->getId());

    }

    function save_tasks_columns_config() {
        ajx_current("empty");
        if (!logged_user() instanceof Contact) return;
        $config = array_var($_POST, 'config');
        if (!$config) return;

        $option_name = 'task panel columns config';
        Env::useHelper('role_default_list_config');
        if (!ensure_task_columns_config_option()) return;
        set_user_config_option($option_name, $config, logged_user()->getId());
    }

}

// TaskController
