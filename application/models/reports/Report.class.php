<?php

  /**
  * Report class
  *
  * 
  */
  class Report extends BaseReport {
  	
  	protected $is_searchable = false;
  	protected $is_commentable = false;
      
    /**
    * Construct the object
    *
    * @param void
    * @return null
    */
    function __construct() {
      parent::__construct();
    } // __construct
    
    /**
	 * Validate before save
	 *
	 * @access public
	 * @param array $errors
	 * @return null
	 */
	function validate($errors) {
		if(trim($this->getObjectName()) == ''){
			$errors[] = lang('report name required');
		}
		if(trim($this->getReportObjectTypeId()) == ''){
			$errors[] = lang('report object type required');
		}
		if (trim($this->getObjectName()) != '' && Reports::nameExists($this->getObjectName(), $this->getId())) {
			$errors[] = lang('report name already exists');
		}
	} // validate
	

	/**
	 * Returns true if $user can access this report
	 *
	 * @param Contact $user
	 * @return boolean
	 */
	function canView(Contact $user) {
		return can_read($user, $this->getMembers(), $this->getObjectTypeId());
	} // canView

	/**
	 * Check if specific user can add reports
	 *
	 * @access public
	 * @param Contact $user
	 * @param Project $project
	 * @return booelean
	 */
	static function canAdd(Contact $user, $context, &$notAllowedMember = '') {
		return can_add($user, $context, Reports::instance()->getObjectTypeId(), $notAllowedMember );
	} // canAdd

	/**
	 * Check if specific user can edit this report
	 *
	 * @access public
	 * @param Contact $user
	 * @return boolean
	 */
	function canEdit(Contact $user) {
        $can_edit = can_write($user, $this->getMembers(), $this->manager()->getObjectTypeId());
        Hook::fire('report_can_edit', $this, $can_edit);
        return $can_edit;
	} // canEdit

	/**
	 * Check if specific user can delete this report
	 *
	 * @access public
	 * @param Contact $user
	 * @return boolean
	 */
	function canDelete(Contact $user) {
		
		$can_delete = can_delete($user, $this->getMembers(), $this->manager()->getObjectTypeId());
		Hook::fire('report_can_delete', $this, $can_delete);
		
		return $can_delete;
	} // canDelete
    
	
	private $report_external_columns = null;
	
	function getReportExternalColumns() {
		if (is_null($this->report_external_columns)) {
			$ot = ObjectTypes::instance()->findById($this->getReportObjectTypeId());
			
			if ($ot instanceof ObjectType && $ot->getHandlerClass() != '') {
				eval('$ot_manager = '.$ot->getHandlerClass().'::instance();');
				
				if ($ot_manager instanceof ContentDataObjects) {
					$external_columns = $ot_manager->getExternalColumns();
					
					if ($ot_manager instanceof Timeslots) {
						$external_columns = array_merge($external_columns, ProjectTasks::instance()->getExternalColumns());
					}
					
					$this->report_external_columns = $external_columns;
				}
			}
		}
		
		return $this->report_external_columns;
	}

	/**
	 * Log detail properties of the columns and conditions of the report. They live in their own tables,
	 * so the generic comparison of object columns does not see them.
	 */
	const LOG_PROPERTY_COLUMNS = 'report_columns';
	const LOG_PROPERTY_CONDITIONS = 'report_conditions';

	/**
	 * Columns and conditions of the report as they were before the changes being saved. Filled in the
	 * old content object by Reports::generateOldContentObjectData().
	 *
	 * @var array
	 */
	public $log_snapshot = null;

	/**
	 * Returns the columns and conditions of the report as stored in the application log details: the
	 * column keys in display order separated by commas and the conditions as a JSON list. Both are
	 * empty strings when the report has none.
	 *
	 * @return array
	 */
	function getLogSnapshot() {
		$snapshot = array(self::LOG_PROPERTY_COLUMNS => '', self::LOG_PROPERTY_CONDITIONS => '');
		if ($this->isNew()) {
			return $snapshot;
		}

		// read the tables directly, ReportColumns::getAllReportColumns() adds columns that are not saved
		$columns = ReportColumns::instance()->findAll(array(
			'conditions' => array('`report_id` = ?', $this->getId()),
			'order' => '`id` ASC',
		));
		$column_keys = array();
		if (is_array($columns)) {
			foreach ($columns as $column) {
				$column_keys[] = self::getLogFieldKey($column->getCustomPropertyId(), $column->getFieldName());
			}
		}
		$snapshot[self::LOG_PROPERTY_COLUMNS] = implode(',', $column_keys);

		$conditions = ReportConditions::instance()->findAll(array(
			'conditions' => array('`report_id` = ?', $this->getId()),
			'order' => '`id` ASC',
		));
		$condition_rows = array();
		if (is_array($conditions)) {
			foreach ($conditions as $condition) {
				$condition_rows[] = array(
					'field' => self::getLogFieldKey($condition->getCustomPropertyId(), $condition->getFieldName()),
					'condition' => $condition->getCondition(),
					'value' => $condition->getValue(),
					'is_parametrizable' => $condition->getIsParametrizable() ? 1 : 0,
				);
			}
		}
		if (count($condition_rows) > 0) {
			$snapshot[self::LOG_PROPERTY_CONDITIONS] = json_encode($condition_rows, JSON_UNESCAPED_UNICODE);
		}

		return $snapshot;
	}

	/**
	 * Returns the key that identifies a report column or condition field, the same one used by the
	 * report form: the custom property id, or the field name for object columns and group columns.
	 *
	 * @param integer $custom_property_id
	 * @param string $field_name
	 * @return string
	 */
	private static function getLogFieldKey($custom_property_id, $field_name) {
		if ($custom_property_id > 0 && !str_starts_with((string) $field_name, 'group_cp_')) {
			return (string) $custom_property_id;
		}
		return (string) $field_name;
	}

	/**
	 * Writes the application log of an action over this report. The log is always silent: nobody is
	 * notified. The columns and conditions are added to the log details when the report is created and
	 * when they change in an edition; for editions generateOldContentObjectData() must be called before
	 * changing the report.
	 *
	 * @param string $action One of the ApplicationLogs::ACTION_* constants
	 * @return ApplicationLog
	 */
	function saveApplicationLog($action) {
		$old_snapshot = null;
		if ($action == ApplicationLogs::ACTION_ADD) {
			$empty_report = new Report();
			$old_snapshot = $empty_report->getLogSnapshot();
		} else if ($action == ApplicationLogs::ACTION_EDIT && $this->old_content_object instanceof Report && is_array($this->old_content_object->log_snapshot)) {
			$old_snapshot = $this->old_content_object->log_snapshot;
		}

		$log = ApplicationLogs::createLog($this, $action, false, true);

		if ($log instanceof ApplicationLog && $log->getRequestChannel() == __FUNCTION__) {
			// without a request channel createLog() names the function that called it, which is this one:
			// name the action that saved the report instead, it tells how the report was changed
			$trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
			$log->setRequestChannel(array_var(array_var($trace, 1, array()), 'function', __FUNCTION__));
			$log->save();
		}

		if (is_array($old_snapshot) && $log instanceof ApplicationLog) {
			$differences = array();
			foreach ($this->getLogSnapshot() as $property => $new_value) {
				$old_value = array_var($old_snapshot, $property, '');
				if ($old_value !== $new_value) {
					$differences[$property] = array('property' => $property, 'old_value' => $old_value, 'new_value' => $new_value);
				}
			}
			if (count($differences) > 0) {
				ApplicationLogDetails::saveObjectDifferences($log, $differences);
			}
		}

		return $log;
	}

	/**
	 * Formats the value of an application log detail of this report to show it in the history. Returns
	 * null for the properties that have no special format, so the generic one is used.
	 *
	 * @param string $property
	 * @param string $value
	 * @return string|null
	 */
	function formatLogDetailValue($property, $value) {
		switch ($property) {
			case self::LOG_PROPERTY_COLUMNS:
				$items = array();
				foreach (explode(',', (string) $value) as $key) {
					if ($key !== '') {
						$items[] = clean($this->getLogFieldLabel($key));
					}
				}
				return self::formatLogDetailList($items);

			case self::LOG_PROPERTY_CONDITIONS:
				$conditions = json_decode((string) $value, true);
				$items = array();
				if (is_array($conditions)) {
					foreach ($conditions as $condition) {
						$operator = (string) array_var($condition, 'condition', '');
						if ($operator == '%') {
							$operator = lang('ends with');
						} else if ($operator != '' && Localization::instance()->lang_exists($operator)) {
							$operator = lang($operator);
						}
						$item = clean($this->getLogFieldLabel((string) array_var($condition, 'field', ''))) . ' ' . clean($operator);
						if (array_var($condition, 'is_parametrizable')) {
							$item .= ' <em>(' . lang('report condition parameter') . ')</em>';
						} else {
							$item .= ' ' . clean((string) array_var($condition, 'value', ''));
						}
						$items[] = $item;
					}
				}
				return self::formatLogDetailList($items);

			case 'report_object_type_id':
				$ot = ObjectTypes::instance()->findById($value);
				return $ot instanceof ObjectType ? clean($ot->getObjectTypeName()) : '';

			case 'order_by':
				return $value == '' ? '' : clean($this->getLogFieldLabel($value));
		}

		return null;
	}

	/**
	 * Renders the items of a log detail value as an html list, as the classification is rendered.
	 *
	 * @param array $items Html of each item
	 * @return string
	 */
	private static function formatLogDetailList($items) {
		if (count($items) == 0) {
			return '';
		}
		return '<ul><li>' . implode('</li><li>', $items) . '</li></ul>';
	}

	/**
	 * Returns the name shown to the user for a column or condition field key of this report. Falls back
	 * to the custom property name or to the key itself when it is not available in the report form
	 * anymore.
	 *
	 * @param string $key
	 * @return string
	 */
	private function getLogFieldLabel($key) {
		static $labels_by_type = array();

		$ot_id = $this->getReportObjectTypeId();
		if (!isset($labels_by_type[$ot_id])) {
			$labels = array();
			if ($ot_id > 0) {
				// same source as the report form, so the history shows the names the user selected
				$reporting_controller = new ReportingController();
				$fields = array_merge($reporting_controller->get_allowed_columns($ot_id), $reporting_controller->get_allowed_columns($ot_id, true));
				foreach ($fields as $field) {
					$labels[(string) $field['id']] = $field['name'];
				}
			}
			$labels_by_type[$ot_id] = $labels;
		}

		if (isset($labels_by_type[$ot_id][$key])) {
			return $labels_by_type[$ot_id][$key];
		}
		if (is_numeric($key)) {
			$cp = CustomProperties::getCustomProperty($key);
			if ($cp instanceof CustomProperty) {
				return $cp->getName();
			}
		}
		return $key;
	}

  } // Report

?>