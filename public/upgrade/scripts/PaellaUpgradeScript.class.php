<?php

/**
 * Paella upgrade script will upgrade FengOffice 3.4.4.64 to FengOffice 3.8.x
 *
 * @package ScriptUpgrader.scripts
 * @version 1.0
 */
class PaellaUpgradeScript extends ScriptUpgraderScript {

	/**
	 * Array of files and folders that need to be writable
	 *
	 * @var array
	 */
	private $check_is_writable = array(
		'/config/config.php',
		'/config',
		'/cache',
		'/tmp',
		'/upload'
	 ); // array

	 /**
	 * Array of extensions taht need to be loaded
	 *
	 * @var array
	 */
	private $check_extensions = array(
		'mysqli', 'gd', 'simplexml'
	); // array

	 /**
	 * Construct the PaellaUpgradeScript
	 *
	 * @param Output $output
	 * @return PaellaUpgradeScript
	 */
	function __construct(Output $output) {
		parent::__construct($output);
		$this->setVersionFrom('3.4.4.52');
		$this->setVersionTo(code_version());
	} // __construct

	function getCheckIsWritable() {
		return $this->check_is_writable;
	}

	function getCheckExtensions() {
		return $this->check_extensions;
	}
	
	/**
	 * Execute the script
	 *
	 * @param void
	 * @return boolean
	 */
	function execute() {
		if (!@mysqli_ping($this->database_connection)) {
			if ($dbc = mysqli_connect(DB_HOST, DB_USER, DB_PASS)) {
				if (mysqli_select_db($dbc, DB_NAME)) {
					$this->printMessage('Upgrade script has connected to the database.');
				} else {
					$this->printMessage('Failed to select database ' . DB_NAME);
					return false;
				}
				$this->setDatabaseConnection($dbc);
			} else {
				$this->printMessage('Failed to connect to database');
				return false;
			}
		}
		
		// ---------------------------------------------------
		//  Check MySQL version
		// ---------------------------------------------------

		$mysql_version = mysqli_get_server_info($this->database_connection);
		if($mysql_version && version_compare($mysql_version, '4.1', '>=')) {
			$constants['DB_CHARSET'] = 'utf8mb4';
			mysqli_query($this->database_connection, "SET NAMES 'utf8mb4'");
			tpl_assign('default_collation', $default_collation = 'collate utf8mb4_unicode_ci');
			tpl_assign('default_charset', $default_charset = 'DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
		} else {
			tpl_assign('default_collation', $default_collation = '');
			tpl_assign('default_charset', $default_charset = '');
		} // if

		$installed_version = installed_version();
		$t_prefix = TABLE_PREFIX;
		$additional_upgrade_steps = array();
						
		// RUN QUERIES
		$total_queries = 0;
		$executed_queries = 0;

		$upgrade_script = "
				SET @old_sql_mode := @@sql_mode ;
				-- derive a new value by removing NO_ZERO_DATE and NO_ZERO_IN_DATE
				SET @new_sql_mode := @old_sql_mode ;
				SET @new_sql_mode := TRIM(BOTH ',' FROM REPLACE(CONCAT(',',@new_sql_mode,','),',NO_ZERO_DATE,'  ,','));
				SET @new_sql_mode := TRIM(BOTH ',' FROM REPLACE(CONCAT(',',@new_sql_mode,','),',NO_ZERO_IN_DATE,',','));
				SET @@sql_mode := @new_sql_mode ;
		";
		
		$v_from = array_var($_POST, 'form_data');
		$original_version_from = array_var($v_from, 'upgrade_from', $installed_version);
		
		
		
		
		// Set upgrade queries	
		// Ensure newer preferences exist even when installed_version() is already high.
		// Note: $installed_version comes from config/installed_version.php, which may already match code_version().
		if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "tasksTemplatesFirstInNewMenu", $this->database_connection)) {
			$upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
				('task panel', 'tasksTemplatesFirstInNewMenu', '0', 'BoolConfigHandler', 0, 0, 'If enabled, Templates appears first in the Tasks New menu')
				ON DUPLICATE KEY UPDATE name=name;
			";
		}
		// Controls the "To" (assigned to) column in the tasks list. Defaults to visible,
		// matching the previous always-on behaviour before the column became removable.
		if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "tasksShowAssignedTo", $this->database_connection)) {
			$upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
				('task panel', 'tasksShowAssignedTo', '1', 'BoolConfigHandler', 1, 0, '')
				ON DUPLICATE KEY UPDATE name=name;
			";
		}
		
		if (version_compare($installed_version, '3.5-alpha') < 0) {
			
			$upgrade_script .= "
				INSERT INTO `".$t_prefix."file_types` (`extension`, `icon`, `is_searchable`, `is_image`) VALUES ('ics', 'ics.png', '0', '0')
				ON DUPLICATE KEY UPDATE `extension`=`extension`;
			";
			if (!$this->checkColumnExists($t_prefix."tab_panels", "url_params", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."tab_panels` ADD COLUMN `url_params` varchar(255) COLLATE 'utf8_unicode_ci' NOT NULL DEFAULT '';
				";
			}
		}
		
		if (version_compare($installed_version, '3.5-beta') < 0) {
			$upgrade_script .= "
				insert into ".$t_prefix."object_members
					select t.object_id, om.member_id, om.is_optimization from ".$t_prefix."timeslots t
					inner join ".$t_prefix."object_members om on om.object_id=t.rel_object_id
					where t.rel_object_id>0
				on duplicate key update ".$t_prefix."object_members.object_id=".$t_prefix."object_members.object_id;
			";
			if (!$this->checkColumnExists($t_prefix."config_options", "options", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."config_options` ADD COLUMN `options` varchar(255) COLLATE 'utf8_unicode_ci' DEFAULT '';
				";
			}
		}
		
		if (version_compare($installed_version, '3.5-beta2') < 0) {
			if (!$this->checkColumnExists($t_prefix."timeslots", "worked_time", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."timeslots` ADD COLUMN `worked_time` int(10)  NOT NULL DEFAULT 0;
				";
			}
			
			$upgrade_script .= "
				update ".$t_prefix."timeslots set worked_time=IF(end_time>0,GREATEST(TIMESTAMPDIFF(MINUTE,start_time,end_time),0) - (subtract/60),0);
			";
		}
		
		
		if (version_compare($installed_version, '3.5.0.3') < 0) {
			$upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
				('task panel', 'tasksShowAssignedToName', '0', 'BoolConfigHandler', 0, 0, '')
				ON DUPLICATE KEY UPDATE name=name;
			";
		}
		
		if (version_compare($installed_version, '3.5.0.3') < 0) {
			$upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
				('task panel', 'tasksTemplatesFirstInNewMenu', '0', 'BoolConfigHandler', 0, 0, 'If enabled, Templates appears first in the Tasks New menu')
				ON DUPLICATE KEY UPDATE name=name;
			";
		}
		
		
		if (version_compare($installed_version, '3.5.0.7') < 0) {
			$upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_categories` (`name`, `is_system`, `type`, `category_order`) VALUES 
					('contact panel', 0, 0, 8)
				ON DUPLICATE KEY UPDATE name=name;
			";
			$upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES 
				 ('contact panel', 'show_inactive_users_in_list', '1', 'BoolConfigHandler', '0', '0', NULL)
				ON DUPLICATE KEY UPDATE name=name;
			";
		}

		
		if (version_compare($installed_version, '3.5.0.10') < 0) {
			$upgrade_script .= "
				INSERT INTO ".$t_prefix."dimension_associations_config (association_id, config_name, value)
					SELECT id, 'autoclassify_in_property_member', '1'
					FROM ".$t_prefix."dimension_member_associations WHERE associated_dimension_id NOT IN (SELECT id FROM ".$t_prefix."dimensions WHERE code='feng_persons')
				ON DUPLICATE KEY UPDATE value=value;
		
				INSERT INTO ".$t_prefix."dimension_associations_config (association_id, config_name, value)
					SELECT id, 'allow_remove_from_property_member', '1'
					FROM ".$t_prefix."dimension_member_associations WHERE associated_dimension_id NOT IN (SELECT id FROM ".$t_prefix."dimensions WHERE code='feng_persons')
				ON DUPLICATE KEY UPDATE value=value;
			";
		}
		
		
		if (version_compare($installed_version, '3.5.1-beta3') < 0) {
			if (!$this->checkColumnExists($t_prefix."contacts", "token_disabled", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."contacts` ADD `token_disabled` varchar(40) COLLATE 'utf8_unicode_ci' NOT NULL DEFAULT '';
				";
				$upgrade_script .= "
					UPDATE `".$t_prefix."contacts` SET `token_disabled`=`token` WHERE user_type > 0 AND disabled=1;
					UPDATE `".$t_prefix."contacts` SET `token`='' WHERE user_type > 0 AND disabled=1;
				";
			}
		}
		
		if (version_compare($installed_version, '3.5.1-rc') < 0) {
			if (!$this->checkValueExists($t_prefix."contact_config_options", 'name', 'show_associated_dims_in_breadcrumbs', $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
					('listing preferences', 'show_associated_dims_in_breadcrumbs', '0', 'BoolConfigHandler', '0', '20', NULL)
					ON DUPLICATE KEY UPDATE category_name=category_name;
				";
			}
		}

        if (version_compare($installed_version, '3.5.1.4') < 0) {
            $upgrade_script .= "
            INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
				VALUES ('mailing', 'disable_notifications_for_object_type', '', 'MultipleObjectTypeConfigHandler', 0, 0, '')
                ON DUPLICATE KEY UPDATE `category_name`=`category_name`;
            ";
            
        }
        
        if (version_compare($installed_version, '3.5.1.5') < 0) {
        	if (!$this->checkColumnExists($t_prefix."contact_config_options", 'options', $this->database_connection)) {
				$upgrade_script .= "
       				ALTER TABLE `".$t_prefix."contact_config_options` ADD `options` varchar(255) COLLATE 'utf8_unicode_ci';
				";
        	}
        }
        
        if (version_compare($installed_version, '3.5.2-beta') < 0) {
        	if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "enable_archive_confirmation", $this->database_connection)) {
	        	$upgrade_script .= "
					INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
						('general', 'enable_archive_confirmation', '1', 'BoolConfigHandler', 0, 0, ''),
						('general', 'enable_trash_confirmation', '1', 'BoolConfigHandler', 0, 0, '')
					ON DUPLICATE KEY UPDATE name=name;
				";
        	}
        	
        	if (!$this->checkKeyExists($t_prefix."sharing_table", "group_id", $this->database_connection)) {
	        	$upgrade_script .= "
					ALTER TABLE `".$t_prefix."sharing_table` ADD INDEX (`group_id`);
				";
        	}
        }

        if (version_compare($installed_version, '3.5.3-beta2') < 0) {
            if (!$this->checkValueExists($t_prefix."config_options", "name", "notifications_add_members_in_subject", $this->database_connection)) {
                $upgrade_script .= "
                   INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
				        VALUES ('mailing', 'notifications_add_members_in_subject', '', 'ManageableDimensionsConfigHandler', 0, 0, '')
                        ON DUPLICATE KEY UPDATE `category_name`=`category_name`;
                ";
            }
        }
        
        if (version_compare($installed_version, '3.5.3-beta2') < 0) {
            $upgrade_script .= "
                CREATE TABLE IF NOT EXISTS `".$t_prefix."contact_external_tokens` (
                `id` int(10) unsigned NOT NULL auto_increment,
                `contact_id` int(10) unsigned NOT NULL,
                `token` text COLLATE utf8_unicode_ci,
                `type` varchar(50) COLLATE utf8_unicode_ci NOT NULL default '',
                `external_key` varchar(255) COLLATE utf8_unicode_ci default '',
                `external_name` varchar(255) COLLATE utf8_unicode_ci default '',
                `created_date` datetime default '0000-00-00 00:00:00',
                `expired_date` datetime default '0000-00-00 00:00:00',
                  PRIMARY KEY  (`id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
            ";
        }
        
        if (version_compare($installed_version, '3.5.3-rc') < 0) {
            if (!$this->checkColumnExists($t_prefix."project_tasks", "mark_as_started", $this->database_connection)) {
                $upgrade_script .= "
					ALTER TABLE `".$t_prefix."project_tasks` ADD `mark_as_started` BOOLEAN NOT NULL default '0';
				";
            }
            
            if (!$this->checkColumnExists($t_prefix."system_permissions", "can_manage_repetitive_properties_of_tasks", $this->database_connection)) {
                $upgrade_script .= "
					ALTER TABLE `".$t_prefix."system_permissions` ADD `can_manage_repetitive_properties_of_tasks` BOOLEAN NOT NULL default '0';
				";
                
                $upgrade_script .= "
                    UPDATE `".$t_prefix."system_permissions` SET `can_manage_repetitive_properties_of_tasks`=1 WHERE `permission_group_id` IN (
                        SELECT permission_group_id FROM `".$t_prefix."contacts` WHERE `user_type` IN (
                            SELECT id FROM `".$t_prefix."permission_groups` WHERE `type`='roles' AND `name` IN ('Super Administrator','Administrator','Manager','Executive')
                        )
                    );";
                
                $upgrade_script .= "
                                    UPDATE `".$t_prefix."system_permissions` set `can_manage_repetitive_properties_of_tasks`=1 WHERE `permission_group_id` IN ( 
                                        SELECT id FROM `".$t_prefix."permission_groups` WHERE `name` IN ('Super Administrator', 'Administrator', 'Manager','Executive')
                                    );";
                
                
                                                                                            
            }
            
            if (!$this->checkColumnExists($t_prefix."max_system_permissions", "can_manage_repetitive_properties_of_tasks", $this->database_connection)) {
                $upgrade_script .= "
					ALTER TABLE `".$t_prefix."max_system_permissions` ADD `can_manage_repetitive_properties_of_tasks` BOOLEAN NOT NULL default '0';
				";
                
                $upgrade_script .= "
                    UPDATE `".$t_prefix."max_system_permissions` SET `can_manage_repetitive_properties_of_tasks`=1 WHERE `permission_group_id` IN (
                        SELECT permission_group_id FROM `".$t_prefix."contacts` WHERE `user_type` IN (
                            SELECT id FROM `".$t_prefix."permission_groups` WHERE `type`='roles' AND `name` IN ('Super Administrator','Administrator','Manager','Executive')
                        )
                    );";
                
                $upgrade_script .= "
                    UPDATE `".$t_prefix."max_system_permissions` set `can_manage_repetitive_properties_of_tasks` = 1
                    WHERE `permission_group_id` IN ( 
                        SELECT `id` 
                        FROM `".$t_prefix."permission_groups`
                        WHERE `name` IN ('Super Administrator', 'Administrator', 'Manager','Executive')
                    );";
            }
            
            $upgrade_script .= "
                INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
				VALUES ('general', 'use_task_work_performed', '1', 'BoolConfigHandler', 0, 0, '')
                ON DUPLICATE KEY UPDATE `category_name`=`category_name`;
            ";
                
            $upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
				('task panel', 'tasksShowQuickMarkAsStarted', '1', 'BoolConfigHandler', 1, 0, '')	
				ON DUPLICATE KEY UPDATE name=name;
			";
                            
        }

        if (version_compare($installed_version, '3.5.3') < 0) {
        	$upgrade_script .= "
				UPDATE `".$t_prefix."custom_properties` SET `type`='datetime' WHERE `type`='date' AND code!='workday';
			";
        	$upgrade_script .= "
				UPDATE `".$t_prefix."custom_property_values` cpv
				INNER JOIN `".$t_prefix."custom_properties` cp ON cpv.custom_property_id=cp.id
				SET cpv.value = DATE_FORMAT(cpv.value, '%Y-%m-%d %H:%i:%s')
				WHERE cp.`type`='datetime' AND cpv.value!='' AND cpv.value != DATE_FORMAT(cpv.value, '%Y-%m-%d %H:%i:%s');
			";
        	
            if (!$this->checkKeyExists($t_prefix."custom_property_values", "object_id", $this->database_connection)) {
                $upgrade_script .= "
					ALTER TABLE `".$t_prefix."custom_property_values`
					ADD INDEX (`object_id`);
				";
            }
            if (!$this->checkKeyExists($t_prefix."custom_property_values", "custom_property_id", $this->database_connection)) {
                $upgrade_script .= "
					ALTER TABLE `".$t_prefix."custom_property_values`
					ADD INDEX (`custom_property_id`);
				";
            }
            if (!$this->checkKeyExists($t_prefix."custom_property_values", "value", $this->database_connection)) {
                $upgrade_script .= "
					ALTER TABLE `".$t_prefix."custom_property_values`
					ADD INDEX (`value`(255));
				";
            }
        }
        
        if (version_compare($installed_version, '3.6.0-beta.1') < 0) {

            $upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
				('task panel', 'tasksShowTimeQuick', '1', 'BoolConfigHandler', 1, 0, '')	
				ON DUPLICATE KEY UPDATE name=name;
			";

            $upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
				('time panel', 'show_start_time_action', '1', 'BoolConfigHandler', 0, 0, '')	
				ON DUPLICATE KEY UPDATE name=name;
			";

            $upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
				('time panel', 'show_pause_time_action', '1', 'BoolConfigHandler', 0, 0, '')	
				ON DUPLICATE KEY UPDATE name=name;
			";

            $upgrade_data = '{"option": [{"value": "1","text": "config_start_calc"},{"value": "2","text": "config_end_calc"},{"value": "3","text": "always_show_modal"}]}';

           $upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`) VALUES
				('time panel', 'automatic_calculation_time', '1', 'ListConfigHandler', 0, 0, '', '".$upgrade_data."')	
				ON DUPLICATE KEY UPDATE `name`=`name`;
			";

            $upgrade_script .= "
                INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
				VALUES ('general', 'show_pause_time_action', '1', 'BoolConfigHandler', 0, 0, '')
                ON DUPLICATE KEY UPDATE `category_name`=`category_name`;
            ";
        }

        if (version_compare($installed_version, '3.6.0-beta.2') < 0) {
            if (!$this->checkColumnExists($t_prefix."currencies", "external_id", $this->database_connection)) {
                $upgrade_script .= "
					ALTER TABLE `" . $t_prefix . "currencies` ADD `external_id` INTEGER UNSIGNED NOT NULL;
				";
            }
        }
        
        if (version_compare($installed_version, '3.6.1-beta') < 0) {
            $upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
				('time panel', 'stop_running_timeslots', '0', 'BoolConfigHandler', '0', '0', '')
				ON DUPLICATE KEY UPDATE `name`=`name`;
			";
        }

        if (version_compare($installed_version, '3.6.1-beta4') < 0) {
            $upgrade_data = '{"option": [{"value": "1","text": "config_start_calc"},{"value": "2","text": "config_end_calc"},{"value": "3","text": "always_show_modal"}]}';

            $upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`) VALUES
				('time panel', 'automatic_calculation_time', '1', 'ListConfigHandler', 0, 0, '', '".$upgrade_data."')	
				ON DUPLICATE KEY UPDATE `name`=`name`;
			";


            $upgrade_data = '{"option": [{"value": "1","text": "config_dates_calc"},{"value": "2","text": "config_hours_calc"},{"value": "3","text": "always_show_modal"}]}';

            $upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`) VALUES
				('time panel', 'automatic_calculation_start_time', '0', 'ListConfigHandler', 0, 0, '', '".$upgrade_data."')	
				ON DUPLICATE KEY UPDATE `name`=`name`;
			";
        }

        if (version_compare($installed_version, '3.6.2-beta3') < 0) {

            $upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`) VALUES
				('contact panel', 'properties_for_contact_component', '', 'ContactPropertySelectorConfigHandler', '0', '0','','contact')	
				ON DUPLICATE KEY UPDATE `name`=`name`;
			";
        }

        if (version_compare($installed_version, '3.6.2-beta6') < 0) {
            if (!$this->checkValueExists($t_prefix."custom_properties","code","prefix_code", $this->database_connection)){
                $upgrade_script .= "
				INSERT INTO ".$t_prefix."custom_properties (object_type_id, name, code, `type`,`is_special`,`description`,`values`,`default_value`,`is_required`,`is_multiple_values`,`property_order`,`visible_by_default`) VALUES
                    ((SELECT id FROM ".$t_prefix."object_types WHERE name='contact'), 'Prefix', 'prefix_code', 'text', 1, '', '', '', 0, 0, 0, 0);
			";
            }


        }

        if (version_compare($installed_version, '3.6.2-beta23') < 0) {
            if (!$this->checkColumnExists($t_prefix."searchable_objects", "assoc_member_id", $this->database_connection)) {
                $upgrade_script .= "
					ALTER TABLE `".$t_prefix."searchable_objects` ADD `assoc_member_id` int(10) unsigned NOT NULL DEFAULT 0;
					ALTER TABLE `".$t_prefix."searchable_objects` ADD INDEX (`assoc_member_id`);
				";
            }
        }

        if (version_compare($installed_version, '3.6.2-beta25') < 0) {

            $upgrade_script .= "
		  		INSERT INTO ".$t_prefix."searchable_objects (rel_object_id, column_name, content)
		  		SELECT contact_id, CONCAT('email_addres',email_type_id), email_address FROM ".$t_prefix."contact_emails
		  		ON DUPLICATE KEY UPDATE `rel_object_id`=`rel_object_id`;
  			";

        }
        
        if (version_compare($installed_version, '3.6.3-rc') < 0) {
        	if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "tasksGroupsPaginationCount", $this->database_connection)) {
		        $upgrade_script .= "
					INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
					('task panel', 'tasksGroupsPaginationCount', '5', 'IntegerConfigHandler', 0, 0, '')
	        		ON DUPLICATE KEY UPDATE name=name;
	        	";
        	}
        }
        
        if (version_compare($installed_version, '3.6.3-rc4') < 0) {
        	if (!$this->checkKeyExists($t_prefix."project_tasks", "start_date", $this->database_connection)) {
        		$upgrade_script .= "
			        ALTER TABLE `".$t_prefix."project_tasks`
			        ADD INDEX (`start_date`),
			        ADD INDEX (`due_date`),
			        ADD INDEX (`completed_by_id`);
				";
        	}
        }
        
        if (version_compare($installed_version, '3.6.3.6') < 0) {
        	// fix broken config options
        	$config_option_options = '{"option": [{"value": "1","text": "config_start_calc"},{"value": "2","text": "config_end_calc"},{"value": "3","text": "always_show_modal"}]}';
        	$upgrade_script .= "
				UPDATE ".$t_prefix."contact_config_options
				SET `options`='$config_option_options',
					`default_value`='config_start_calc'
				WHERE name='automatic_calculation_time';
        	";
        }
        

        // remove repeating_task config option
        if (version_compare($installed_version, '3.6.3.17') < 0) {
        	$upgrade_script .= "
        		DELETE FROM ".TABLE_PREFIX."config_options WHERE name='repeating_task';
        	";
        }
        

        // remove repeating_task config option
        if (version_compare($installed_version, '3.7.0-beta7') < 0) {
        	if (!$this->checkValueExists($t_prefix."contact_config_categories", "name", "reporting", $this->database_connection)) {
	        	$upgrade_script .= "
	        		INSERT INTO `".$t_prefix."contact_config_categories` (`name`, `is_system`, `type`, `category_order`) VALUES 
					('reporting', 0, 0, 15);
	        	";
	        	$upgrade_script .= "
					INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
					('reporting', 'report_time_colums_display', 'friendly', 'TimeFormatConfigHandler', 0, 1, '');
	        	";
        	}
        }

        if (version_compare($installed_version, '3.7.1-rc') < 0) {
        	if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "trash_objects_in_member_after_delete", $this->database_connection)) {
        		$upgrade_script .= "
					INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
					('general', 'trash_objects_in_member_after_delete', '0', 'BoolConfigHandler', 1, 0, '');
	        	";
        	}
        }
        
        if (version_compare($installed_version, '3.7.1-rc2') < 0) {
        	$upgrade_script .= "
        		UPDATE ".$t_prefix."contact_config_options SET `default_value`='0' WHERE `name`='trash_objects_in_member_after_delete';
        	";
        }
        
        if (version_compare($installed_version, '3.7.2-alpha2') < 0) {
        	$upgrade_script .= "
        		CREATE TABLE IF NOT EXISTS `".$t_prefix."application_log_details` (
				  `application_log_id` int NOT NULL,
				  `property` varchar(128) COLLATE 'utf8_unicode_ci' NOT NULL,
				  `old_value` text COLLATE 'utf8_unicode_ci' NOT NULL,
				  `new_value` text COLLATE 'utf8_unicode_ci' NOT NULL,
				  PRIMARY KEY (`application_log_id`,`property`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
        	";
        }
        
        if (version_compare($installed_version, '3.7.2.4') < 0) {
        	if (!$this->checkColumnExists($t_prefix."contacts", "default_hour_type_id", $this->database_connection)) {
	        	$upgrade_script .= "
					ALTER TABLE `".TABLE_PREFIX."contacts` ADD `default_hour_type_id` int(10) unsigned NOT NULL DEFAULT 0;
				";
        	}
        }
        
        if (version_compare($installed_version, '3.8.0.17') < 0) {
        	if (!$this->checkValueExists($t_prefix."config_options", "name", "use_time_quick_add_row", $this->database_connection)) {
	        	$upgrade_script .= "
	                INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
					VALUES ('general', 'use_time_quick_add_row', '1', 'BoolConfigHandler', 0, 0, '')
	                ON DUPLICATE KEY UPDATE `category_name`=`category_name`;
	            ";
        	}
        }
        
        if (version_compare($installed_version, '3.8.1.6') < 0) {
        	// fix default values for datetime columns in tasks table, to prevent errors if mysql is configured too strict
        	$upgrade_script .= "
				ALTER TABLE `".$t_prefix."project_tasks`
				CHANGE `due_date` `due_date` datetime NOT NULL,
				CHANGE `start_date` `start_date` datetime NOT NULL,
				CHANGE `completed_on` `completed_on` datetime NOT NULL,
				CHANGE `repeat_end` `repeat_end` datetime NOT NULL;
			";
        	
        	if (!$this->checkColumnExists($t_prefix."project_tasks", "move_direction_non_working_days", $this->database_connection)) {
        		$upgrade_script .= "
					ALTER TABLE `".TABLE_PREFIX."project_tasks` ADD `move_direction_non_working_days` varchar(255) DEFAULT 'advance';
				";
        	}
        }
        
        if (version_compare($installed_version, '3.8.1.9') < 0) {
        	if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "decimals_separator", $this->database_connection)) {
        		$upgrade_script .= "
					INSERT INTO `".TABLE_PREFIX."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`) VALUES
			        ('general', 'decimals_separator', '.', 'ListConfigHandler', '0', '0', ' ', '{\"option\": [{\"value\": \".\",\"text\": \".\"},{\"value\": \",\",\"text\": \",\"}]}'),
			        ('general', 'thousand_separator', ',', 'ListConfigHandler', '0', '0', ' ', '{\"option\": [{\"value\": \".\",\"text\": \".\"},{\"value\": \",\",\"text\": \",\"}]}'),
					('general', 'decimal_digits', '2', 'IntegerConfigHandler', '0', '0', ' ', '');
				";
        	}
        }
		
		if (version_compare($installed_version, '3.8.1.12') < 0) {
			if (!$this->checkValueExists($t_prefix."config_options", "name", "use_task_estimated_time", $this->database_connection)) {
				$upgrade_script .= "
                INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
				VALUES ('general', 'use_task_estimated_time', '1', 'BoolConfigHandler', 0, 0, '')
                ON DUPLICATE KEY UPDATE `category_name`=`category_name`;
            ";
			}
			if (!$this->checkValueExists($t_prefix."config_options", "name", "use_task_pending_time", $this->database_connection)) {
				$upgrade_script .= "
                INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
				VALUES ('general', 'use_task_pending_time', '1', 'BoolConfigHandler', 0, 0, '')
                ON DUPLICATE KEY UPDATE `category_name`=`category_name`;
            ";
			}
			if (!$this->checkValueExists($t_prefix."config_options", "name", "use_task_percent_completed", $this->database_connection)) {
				$upgrade_script .= "
                INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
				VALUES ('general', 'use_task_percent_completed', '1', 'BoolConfigHandler', 0, 0, '')
                ON DUPLICATE KEY UPDATE `category_name`=`category_name`;
            ";
			}
		}
        

		if (version_compare($installed_version, '3.8.1.17') < 0) {
			$upgrade_script .= "
				ALTER TABLE ".$t_prefix."contact_config_options MODIFY `options` varchar(1000);
				";
			
			$upgrade_data = '{"option": [{"value": "Portrait","text": "config_pdf_layout_portrait"},{"value": "Landscape","text": "config_pdf_layout_landscape"}]}';

			$upgrade_script .= "
				 INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`) VALUES
				 ('reporting', 'pdf_page_layout', 'Portrait', 'ListConfigHandler', 0, 0, '', '".$upgrade_data."')	
				 ON DUPLICATE KEY UPDATE `name`=`name`;
			 ";

			$upgrade_data = '{"option": [{"value": "A0","text": "config_pdf_size_A0"},{"value": "A1","text": "config_pdf_size_A1"},{"value": "A2","text": "config_pdf_size_A2"},{"value": "A3","text": "config_pdf_size_A3"},{"value": "A4","text": "config_pdf_size_A4"},{"value": "A5","text": "config_pdf_size_A5"},{"value": "Legal","text": "config_pdf_size_legal"},{"value": "Letter","text": "config_pdf_size_letter"}]}';

			$upgrade_script .= "
				 INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`) VALUES
				 ('reporting', 'pdf_page_size', 'A4', 'ListConfigHandler', 0, 0, '', '".$upgrade_data."')	
				 ON DUPLICATE KEY UPDATE `name`=`name`;
			 ";
		}


		if (version_compare($installed_version, '3.8.1.18') < 0) {
			
			// prevent mysql errors with default values when settings are too strict
			$upgrade_script .= "
				ALTER TABLE `".$t_prefix."objects`
				CHANGE `created_on` `created_on` datetime NOT NULL AFTER `name`,
				CHANGE `updated_on` `updated_on` datetime NOT NULL AFTER `created_by_id`,
				CHANGE `trashed_on` `trashed_on` datetime DEFAULT NULL AFTER `updated_by_id`,
				CHANGE `archived_on` `archived_on` datetime DEFAULT NULL AFTER `trashed_by_id`,
				CHANGE `timezone_id` `timezone_id` int(10) unsigned NOT NULL DEFAULT '0' AFTER `archived_by_id`,
				CHANGE `timezone_value` `timezone_value` int(10) NOT NULL DEFAULT '0' AFTER `timezone_id`;
			";
			
			
			if (!$this->checkColumnExists($t_prefix."reports", "function_url", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."reports` ADD `function_url` varchar(255) DEFAULT '' AFTER `code`;
				";
			}
			
			$gb_options_col = "";
			$gb_options_val = "";
			if ($this->checkColumnExists($t_prefix."reports", "group_by_options", $this->database_connection)) {
				$gb_options_col .= ", group_by_options";
				$gb_options_val .= ", ''";
			}
			if ($this->checkColumnExists($t_prefix."reports", "date_format", $this->database_connection)) {
				$gb_options_col .= ", date_format";
				$gb_options_val .= ", ''";
			}

			$upgrade_script .= "
			INSERT INTO `".$t_prefix."objects` (`object_type_id`, `name`, `created_on`, `created_by_id`, `updated_on`, `updated_by_id`, `trashed_by_id`, `archived_by_id`) VALUES
			((SELECT id FROM ".$t_prefix."object_types WHERE name='report'), 'task time report', NOW(), 0, NOW(), 0, 0, 0);
			";

			$upgrade_script .= "
			INSERT INTO `".$t_prefix."reports` (`object_id`, `description`, `report_object_type_id`, `order_by`, `is_order_by_asc`, `ignore_context`, `is_default`, `code`, `function_url` $gb_options_col) VALUES
			((SELECT max(id) FROM ".$t_prefix."objects WHERE object_type_id=(SELECT id FROM ".$t_prefix."object_types WHERE name='report')), 'task time report description', (SELECT id FROM ".$t_prefix."object_types WHERE name='timeslot'), '', 1, 1, 1, 'total_task_times_report', '?c=reporting&a=total_task_times_p' $gb_options_val);
			";
		}
		
		
		if (version_compare($installed_version, '3.8.1.21') < 0) {
			
			$upgrade_script .= "
				UPDATE `".$t_prefix."objects` SET `trashed_on`=0 WHERE `trashed_on` IS NULL;
				UPDATE `".$t_prefix."objects` SET `archived_on`=0 WHERE `archived_on` IS NULL;
				UPDATE `".$t_prefix."objects` SET `trashed_by_id`=0 WHERE `trashed_by_id` IS NULL;
				UPDATE `".$t_prefix."objects` SET `archived_by_id`=0 WHERE `archived_by_id` IS NULL;
			";
		}
		
		if (version_compare($installed_version, '3.8.1.24') < 0) {
			
			$upgrade_script .= "
				ALTER TABLE `".$t_prefix."project_tasks` ADD INDEX (`original_task_id`);
			";
			$upgrade_script .= "
				ALTER TABLE `".$t_prefix."config_options` CHANGE `options` `options` varchar(511) COLLATE 'utf8_unicode_ci' DEFAULT '';
			";
		}

		if (version_compare($installed_version, '3.8.2-beta') < 0) {
        	$upgrade_script .= "
        		UPDATE ".$t_prefix."contact_config_options SET `default_value`='1' WHERE `name`='automatic_calculation_time';
			";
			$upgrade_script .= "
        		UPDATE ".$t_prefix."contact_config_options SET `default_value`='1' WHERE `name`='automatic_calculation_start_time';
        	";
      
     		$upgrade_script .= "			
				UPDATE ".$t_prefix."system_permissions SET can_see_assigned_to_other_tasks=0
				WHERE permission_group_id IN (SELECT id FROM ".$t_prefix."permission_groups WHERE name IN ('Executive','Collaborator Customer', 'Internal Collaborator', 'External Collaborator', 'Guest Customer', 'Guest'));
				UPDATE ".$t_prefix."max_system_permissions SET can_see_assigned_to_other_tasks=0
				WHERE permission_group_id IN (SELECT id FROM ".$t_prefix."permission_groups WHERE name IN ('Internal Collaborator', 'External Collaborator'));
				UPDATE ".$t_prefix."system_permissions SET can_see_assigned_to_other_tasks=0
				WHERE permission_group_id IN (SELECT permission_group_id FROM ".$t_prefix."contacts WHERE user_type IN (SELECT id FROM ".$t_prefix."permission_groups WHERE name IN ('Executive','Collaborator Customer', 'Internal Collaborator', 'External Collaborator', 'Guest Customer', 'Guest')));
			";

     		if (!$this->checkColumnExists($t_prefix."system_permissions", "can_see_others_timeslots", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."system_permissions` ADD COLUMN `can_see_others_timeslots` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1;
					ALTER TABLE `".$t_prefix."max_system_permissions` ADD COLUMN `can_see_others_timeslots` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1;
				";
     		}
     		
			$upgrade_script .= "
				UPDATE ".$t_prefix."system_permissions SET can_see_others_timeslots=can_see_assigned_to_other_tasks;
				
				UPDATE ".$t_prefix."max_system_permissions SET can_see_others_timeslots=can_see_assigned_to_other_tasks;
			";

        }
        
        if (version_compare($installed_version, '3.8.3.1-beta') < 0) {
        	if (!$this->checkValueExists($t_prefix."config_options", "name", "reclassify_time_when_linking_task", $this->database_connection)) {
        		$upgrade_script .= "
	                INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
					VALUES ('general', 'reclassify_time_when_linking_task', '1', 'BoolConfigHandler', 0, 0, '')
	                ON DUPLICATE KEY UPDATE `category_name`=`category_name`;
	            ";
        	}
        }
        
        if (version_compare($installed_version, '3.8.4.0') < 0) {
        	if (!$this->checkValueExists($t_prefix."config_options", "name", "show_company_info_report_print", $this->database_connection)) {
        		$upgrade_script .= "
	                INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
					VALUES ('reports', 'show_company_info_report_print', '1', 'BoolConfigHandler', 0, 0, '')
	                ON DUPLICATE KEY UPDATE `category_name`=`category_name`;
	            ";
        	}
        }
        
        if (version_compare($installed_version, '3.8.5.0') < 0) {
        	$upgrade_script .= "
				UPDATE `".$t_prefix."config_options` set `value`='default' where `name`='theme';
			";
		}
		
		if (version_compare($installed_version, '3.8.5.2') < 0) {
			$upgrade_script .= "
				UPDATE `".$t_prefix."contact_config_options` set `default_value`='1' where `name`='listingContactsBy';
			";
        }
		
		if (version_compare($installed_version, '3.8.5.3') < 0) {
        	if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "widget_dimensions", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`)
					VALUES ('system', 'widget_dimensions', '', 'AllDimensionsConfigHandler', '1', '0', NULL, NULL);
				";
			}
		}
		
		if (version_compare($installed_version, '3.8.5.12') < 0) {
        	if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "tasksShowWorkPerformedDeleteAllButton", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`)
					VALUES ('task panel', 'tasksShowWorkPerformedDeleteAllButton', '1', 'BoolConfigHandler', '0', '0', NULL, NULL);
				";
			}
		}
		
		if (version_compare($installed_version, '3.8.5.17') < 0) {
        	if (!$this->checkColumnExists($t_prefix."im_types", "disabled", $this->database_connection)) {
                $upgrade_script .= "
					ALTER TABLE `".$t_prefix."im_types` ADD `disabled` TINYINT(1) NOT NULL default '0';
				";
			}
			$upgrade_script .= "
				UPDATE `".$t_prefix."im_types` set `disabled`='1' where `name` IN ('ICQ', 'AIM', 'MSN', 'Yahoo!', 'Skype', 'Jabber');
			";
			if (!$this->checkValueExists($t_prefix."im_types", "name", "Twitter", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."im_types` (`name`, `icon`)
					VALUES ('Twitter', 'twitter.svg');
				";
			}
			if (!$this->checkValueExists($t_prefix."im_types", "name", "Facebook", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."im_types` (`name`, `icon`)
					VALUES ('Facebook', 'facebook.svg');
				";
			}
			if (!$this->checkValueExists($t_prefix."im_types", "name", "LinkedIn", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."im_types` (`name`, `icon`)
					VALUES ('LinkedIn', 'linkedin.svg');
				";
			}
			
			
		}
		


			if (version_compare($installed_version, '3.8.5.19') < 0) {
        	if (!$this->checkColumnExists($t_prefix."custom_properties", "default_currency_id", $this->database_connection)) {
                $upgrade_script .= "
					ALTER TABLE `".$t_prefix."custom_properties` ADD `default_currency_id` INT(2) NOT NULL default '1';
				";
			}
			
			if (!$this->checkColumnExists($t_prefix."custom_property_values", "currency_id", $this->database_connection)) {
                $upgrade_script .= "
					ALTER TABLE `".$t_prefix."custom_property_values` ADD `currency_id` INT(2) NOT NULL default '0';
				";
			}
			
    }
    

    	if (version_compare($installed_version, '3.8.5.20') < 0) {
        	if (!$this->checkColumnExists($t_prefix."custom_properties", "contact_type", $this->database_connection)) {
                $upgrade_script .= "
					ALTER TABLE `".$t_prefix."custom_properties` ADD `contact_type` VARCHAR(255) NOT NULL default 'all';
				";
			}
		}
		
		if (version_compare($installed_version, '3.8.5.24') < 0) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."member_property_members`
					ADD INDEX (`association_id`, `member_id`, `property_member_id`);
				";
		}
		
		if (version_compare($installed_version, '3.8.5.42') < 0) {
			if (!$this->checkColumnExists($t_prefix."dimension_associations_config", "type", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."dimension_associations_config`
					ADD `type` varchar(255) COLLATE 'utf8_unicode_ci' NOT NULL DEFAULT 'boolean' AFTER `config_name`;
				";
			}
			if (!$this->checkColumnExists($t_prefix."dimension_member_associations", "code", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."dimension_member_associations`
					ADD `code` varchar(255) COLLATE 'utf8_unicode_ci' NOT NULL DEFAULT '';
				";
			}
			$upgrade_script .= "
				update ".$t_prefix."dimension_member_associations dma
				set dma.code = coalesce(concat((select name from ".$t_prefix."object_types where id=dma.object_type_id),'_',(select name from ".$t_prefix."object_types where id=dma.associated_object_type_id)),'')
				where dma.code='';
			";
		}
		
		if (version_compare($installed_version, '3.8.5.44') < 0) {
			if ($this->checkKeyExists($t_prefix."objects", "archived_on", $this->database_connection)) {
				// archived_on index is causing performance issues in queries
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."objects`
					ADD INDEX (`archived_by_id`),
					DROP INDEX `archived_on`;
				";
			}
		}

		if (version_compare($installed_version, '3.8.5.67') < 0) {
			
			if (!$this->checkColumnExists($t_prefix."contact_config_categories", "located_under", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."contact_config_categories` ADD COLUMN `located_under` TINYINT(3) UNSIGNED NOT NULL DEFAULT 0;
				";
			}
			
			if (!$this->checkValueExists($t_prefix."contact_config_categories", "name", "connected systems", $this->database_connection)) {
				// Add 'Connect systems' contact config category
				$upgrade_script .= "
	        		INSERT INTO `".$t_prefix."contact_config_categories` (`name`, `is_system`, `type`, `category_order`, `located_under`) VALUES
					('connected systems', 0, 0, 9, 0);
				";
			}
		}

		if (version_compare($installed_version, '3.8.6.22') < 0) {
			// Delete custom property values that belong to the deleted objects
			$upgrade_script .= "
				DELETE FROM `".$t_prefix."custom_property_values`
				WHERE object_id NOT IN (select id from `".$t_prefix."objects`);
			";	
		}

		if (version_compare($installed_version, '3.8.6.27') < 0) {
			// option Minimum number of characters for dimension search
			if (!$this->checkValueExists($t_prefix."config_options", "name", "minimum_characters_dimension_search", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`)
					VALUES ('general', 'minimum_characters_dimension_search', '3', 'IntegerConfigHandler', '0', '0', 'Minimum number of characters for dimension search', '');
				";
			}
		}	
		
		if (version_compare($installed_version, '3.8.7.0-beta2') < 0) {
			// default type for address inputs
			if (!$this->checkValueExists($t_prefix."config_options", "name", "default_type_address", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
					VALUES ('clients_and_contacts', 'default_type_address', '1', 'DefaultTypeAddressConfigHandler', '0', '0', '');
				";
			}
		}

		if (version_compare($installed_version, '3.8.8.0') < 0) {
			$upgrade_script .= "
            UPDATE `" . $t_prefix . "config_options` SET `name` = 'default_type_address' WHERE `category_name` = 'clients_and_contacts' AND `name` = 'defaultTypeAddress';
			";
		}

		if (version_compare($installed_version, '3.9.0.0-beta9') < 0) {

			if (!$this->checkColumnExists("" . $t_prefix . "file_types", "friendly_name", $this->database_connection)) {

				$upgrade_script .= "
                    ALTER TABLE `" . $t_prefix . "file_types` ADD `friendly_name` varchar(100) COLLATE 'utf8_unicode_ci' NOT NULL default '';
                ";

				$upgrade_script .= "
                    INSERT INTO `" . $t_prefix . "file_types` (`extension`, `icon`, `is_searchable`, `is_image`, `friendly_name`) VALUES
                    ('pptx', 'ppt.png', 0, 0, 'powerpoint xml presentation'),
                    ('xlsb', 'xls.png', 0, 0, 'excel binary spreadsheet'),
                    ('csv', 'archive.png', 0, 0, 'comma separated values file');
                ";
			}
		}

		if (version_compare($installed_version, '3.9.3.0') < 0) {
			$upgrade_options_data = '{"no_empty_value":1, "option": [{"value": "1","text": "config_allow_stop_timer"},{"value": "2","text": "config_allow_pause_timer"},{"value": "3","text": "config_let_timer_continue"}]}';

			$upgrade_script .= "
				UPDATE `".$t_prefix."contact_config_options` 
				SET `default_value`='3',
				`config_handler_class`='ListConfigHandler',
				`options`='".$upgrade_options_data."'
				WHERE `name`='stop_running_timeslots';
			";

			$upgrade_script .= "
				UPDATE `".$t_prefix."contact_config_option_values` 
				SET `value`='3' 
				WHERE `option_id`=(SELECT id 
				                   FROM `".$t_prefix."contact_config_options` 
								   WHERE `name`='stop_running_timeslots');
			";
		}


		if (version_compare($installed_version, '3.9.3.0-beta') < 0) {
			// default type for address inputs
			if (!$this->checkValueExists($t_prefix."config_options", "name", "default_country_address", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
					VALUES ('clients_and_contacts', 'default_country_address', 'us', 'DefaultCountryAddressConfigHandler', '0', '0', '');
				";
			}
		}

		if (version_compare($installed_version, '3.10.4.0') < 0) {
			// add more possible actions to application logs table
			$upgrade_script .= "
				ALTER TABLE `".$t_prefix."application_logs`
				CHANGE `action` `action` enum('upload','open','close','delete','edit','add','trash','untrash','subscribe','unsubscribe','tag','comment','link','unlink','login','logout','untag','archive','unarchive','move','copy','read','download','checkin','checkout','relation_added','relation_edited','relation_removed');
			";
		}


		if (version_compare($installed_version, '3.10.4.0-beta1') < 0) {
			// Add 'overall_worked_time_plus_subtasks' column to project_tasks table
        	if (!$this->checkColumnExists($t_prefix."project_tasks", "overall_worked_time_plus_subtasks", $this->database_connection)) {
        		$upgrade_script .= "
					ALTER TABLE `".$t_prefix."project_tasks` ADD `overall_worked_time_plus_subtasks` int(10) unsigned NOT NULL DEFAULT '0';
				";
        	}
			// Add 'total_time_estimate' column to project_tasks table
			if (!$this->checkColumnExists($t_prefix."project_tasks", "total_time_estimate", $this->database_connection)) {
        		$upgrade_script .= "
					ALTER TABLE `".$t_prefix."project_tasks` ADD `total_time_estimate` int(10) unsigned NOT NULL DEFAULT '0';
				";
        	}

			// Add 'tasksShowTotalTimeWorked' contact config option
			if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "tasksShowTotalTimeWorked", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES ('task panel', 'tasksShowTotalTimeWorked', '0', 'BoolConfigHandler', 1, 0, '')
					ON DUPLICATE KEY UPDATE name=name;
				";
			}

			// Add 'tasksShowTotalTimeEstimates' contact config option
			if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "tasksShowTotalTimeEstimates", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES ('task panel', 'tasksShowTotalTimeEstimates', '0', 'BoolConfigHandler', 1, 0, '')
					ON DUPLICATE KEY UPDATE name=name;
				";
			}

		}

		if (version_compare($installed_version, '3.10.4.0-beta6') < 0) {
			// Add 'total_time_estimate' column to project_tasks table
			if (!$this->checkColumnExists($t_prefix."project_tasks", "is_manual_percent_completed", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."project_tasks` ADD `is_manual_percent_completed` BOOLEAN NOT NULL default '0';
				";
			}
		}

		if (version_compare($installed_version, '3.10.4.0-rc1') < 0) {
			// Add 'total_time_estimate' column to template_tasks table
			if (!$this->checkColumnExists($t_prefix."template_tasks", "is_manual_percent_completed", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."template_tasks` ADD `is_manual_percent_completed` BOOLEAN NOT NULL default '0';
				";
			}
		}

		if (version_compare($installed_version, '3.10.5.0') < 0) {
			// Add 'total_time_estimate' column to template_tasks table
			if (!$this->checkColumnExists($t_prefix."application_logs", "full_request", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."application_logs`
					ADD `full_request` text COLLATE 'utf8_unicode_ci' NULL,
					ADD `request_channel` varchar(511) COLLATE 'utf8_unicode_ci' DEFAULT '';
				";
			}
		}

		if (version_compare($installed_version, '3.10.6.3') < 0) {
			if (!$this->checkValueExists($t_prefix."config_options", "name", "installed_version", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
					VALUES ('system', 'installed_version', '', 'StringConfigHandler', '1', '0', '');
				";
			}
		}

		if (version_compare($installed_version, '3.11.1.0') < 0) {
			if (!$this->checkValueExists($t_prefix."config_options", "name", "ignored_dims_task_related_objs", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`)
					VALUES ('general', 'ignored_dims_task_related_objs', '', 'ManageableDimensionsConfigHandler', '0', '0', '', '');
				";
			}
		}


		if (version_compare($installed_version, '3.11.1.12') < 0) {
			if (!$this->checkValueExists($t_prefix."config_options", "name", "users_that_can_mark_as_invoiced", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`)
					VALUES ('system', 'users_that_can_mark_as_invoiced', '', 'StringConfigHandler', '0', '0', '', '');
				";
			}
		}

		
		if (version_compare($installed_version, '3.11.2.0-beta2') < 0) {
			// add more possible actions to application logs table
			$upgrade_script .= "
				ALTER TABLE `".$t_prefix."application_logs`
				CHANGE `action` `action` enum('upload','open','close','delete','edit','add','trash','untrash','subscribe','unsubscribe','tag','comment','link','unlink','login','logout','untag','archive','unarchive','move','copy','read','download','checkin','checkout','relation_added','relation_edited','relation_removed','print','mark_as_spam','unmark_as_spam','forward','reply','reply_all');
			";

			$upgrade_script .= "
    			UPDATE `".$t_prefix."tab_panels` 
    			SET `icon_cls` = 'ico-mails' 
   				WHERE id='mails-panel';
			";
		
			// default type for Email inputs
			if (!$this->checkValueExists($t_prefix . "config_options", "name", "default_type_email", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `" . $t_prefix . "config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
					VALUES ('clients_and_contacts', 'default_type_email', '1', 'DefaultTypeEmailConfigHandler', '0', '0', '');
				";
			}

			if (!$this->checkValueExists($t_prefix . "config_options", "name", "default_type_phone", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `" . $t_prefix . "config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
					VALUES ('clients_and_contacts', 'default_type_phone', '1', 'DefaultTypePhoneConfigHandler', '0', '0', '');
				";
			}
		}
    
		// Add 'listing order' contact config option
		if (version_compare($installed_version, '3.11.2.0-beta3') < 0) {
			if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "tasksListingOrder", $this->database_connection)) {
				$upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`)
				VALUES ('task panel', 'tasksListingOrder', 'ASC', 'StringConfigHandler', 1, 0, NULL, NULL);
				";
			}
		}
		

		if (version_compare($installed_version, '3.11.2.0') < 0) {
			if (!$this->checkValueExists($t_prefix . "config_options", "name", "mandatory_email_on_contacts", $this->database_connection)) {
				$upgrade_script .= "
    			INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`)
    			VALUES ('clients_and_contacts', 'mandatory_email_on_contacts', '0', 'BoolConfigHandler', '0', '0', '', '');
			";
			}

		}



		// Adds reopen task permission 
		if (version_compare($installed_version, '3.11.3.0-rc2') < 0) {
			if (!$this->checkColumnExists($t_prefix."system_permissions", "can_reopen_task", $this->database_connection)) {
				$upgrade_script .= "
				ALTER TABLE `".$t_prefix."system_permissions`
				ADD COLUMN `can_reopen_task` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0;";
			}
			if (!$this->checkColumnExists($t_prefix."max_system_permissions", "can_reopen_task", $this->database_connection)) {
				$upgrade_script .= "
				ALTER TABLE `".$t_prefix."max_system_permissions`
				ADD COLUMN `can_reopen_task` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0;";
			}

			$upgrade_script .= "
			UPDATE `".$t_prefix."system_permissions` set `can_reopen_task` = 1
			WHERE `permission_group_id` IN ( 
				SELECT `id` 
				FROM `".$t_prefix."permission_groups`
				WHERE `name` IN ('Super Administrator', 'Administrator', 'Manager','Executive')
			);";

			$upgrade_script .= "
			UPDATE `".$t_prefix."max_system_permissions` set `can_reopen_task` = 1
			WHERE `permission_group_id` IN ( 
				SELECT `id` 
				FROM `".$t_prefix."permission_groups`
				WHERE `name` IN ('Super Administrator', 'Administrator', 'Manager','Executive', 'Internal Collaborator')
			);";
		}

		if (version_compare($installed_version, '3.11.6.0') < 0) { // check if the column doesn't exist for all versions below 3.11.6
			// Add 'remaining_time' column to project_tasks table
        	if (!$this->checkColumnExists($t_prefix."project_tasks", "remaining_time", $this->database_connection)) {
        		$upgrade_script .= "
					ALTER TABLE `".$t_prefix."project_tasks` ADD `remaining_time` int(10) NOT NULL DEFAULT '0';
				";
        	}
			// Add 'total_remaining_time' column to project_tasks table
			if (!$this->checkColumnExists($t_prefix."project_tasks", "total_remaining_time", $this->database_connection)) {
        		$upgrade_script .= "
					ALTER TABLE `".$t_prefix."project_tasks` ADD `total_remaining_time` int(10) NOT NULL DEFAULT '0';
				";
        	}


			// Ensure that is_mail_rule column exists in app logs table
			if (!$this->checkColumnExists($t_prefix . "application_logs", "is_mail_rule", $this->database_connection)) {
				$upgrade_script .= "
						ALTER TABLE `" . $t_prefix . "application_logs`
						ADD COLUMN `is_mail_rule` TINYINT(1) DEFAULT 0;
						";
			}
			
			// Add 'tasksShowRemainingTime' contact config option
			if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "tasksShowRemainingTime", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES ('task panel', 'tasksShowRemainingTime', '0', 'BoolConfigHandler', 1, 0, '')
					ON DUPLICATE KEY UPDATE name=name;
				";
			}

			// Add 'tasksShowTotalRemainingTime' contact config option
			if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "tasksShowTotalRemainingTime", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES ('task panel', 'tasksShowTotalRemainingTime', '0', 'BoolConfigHandler', 1, 0, '')
					ON DUPLICATE KEY UPDATE name=name;
				";
			}

		}

		if (version_compare($installed_version, '3.11.7.0') < 0) {
			// We must add this columns here because objects table is used before plugin updates are executed
			if ($this->checkPluginInstalled("quickbooks", TABLE_PREFIX, $this->database_connection) && 
				!$this->checkColumnExists($t_prefix."objects", "quickbooks_online_error_id", $this->database_connection)) {
				
					$upgrade_script .= "
						ALTER TABLE `".TABLE_PREFIX."objects`
						ADD `quickbooks_online_error_id` int(10) unsigned NOT NULL DEFAULT '0',
						ADD `quickbooks_online_error_message` varchar(255) NOT NULL DEFAULT '',
						ADD `quickbooks_online_sync_attempts` int(10) unsigned NOT NULL DEFAULT '0';
					";

			}

			if (!$this->checkValueExists($t_prefix . "config_options", "name", "filter_users_by_company", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` 
					(`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`) VALUES 
					('general', 'filter_users_by_company', '0', 'BoolConfigHandler', '0', '0', 'is used to enable or not, the list of users on different objects filter by company or not.', '');
				";
			}
		}


		// Add 'match_subtask_percent_completed' config option to task_workflow category
		if (version_compare($installed_version, '3.11.10.0') < 0) {
			if (!$this->checkValueExists($t_prefix . "config_options", "name", "match_subtask_percent_completed", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` 
					(`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`) VALUES 
					('task_workflow', 'match_subtask_percent_completed', '0', 'BoolConfigHandler', '0', '0', '', '');
				";
			}
			
			// Add 'contact_quickadd_inputs' config option to clients and contacts category
			if (!$this->checkValueExists($t_prefix . "config_options", "name", "contact_quickadd_inputs", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`) VALUES
					('clients_and_contacts', 'contact_quickadd_inputs', 'first_name,surname,email,phone,address', 'ObjectTypePropertiesConfigHandler', '0', '0', '', CONCAT('{\"ot\": \"', (SELECT id FROM ".$t_prefix."object_types WHERE name = 'contact'), '\"}'))
					ON DUPLICATE KEY UPDATE `name` = `name`;
				";
			}
		}
    
    
		if (version_compare($installed_version, '3.11.10.1') < 0) {
			// Add 'contact_quickadd_view_info' config option to clients and contacts category



			if (!$this->checkValueExists($t_prefix . "config_options", "name", "contact_quickadd_view_info", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`) VALUES
					('clients_and_contacts', 'contact_quickadd_view_info', 'name,email,phone', 'ObjectTypePropertiesConfigHandler', '0', '0', '', CONCAT('{\"ot\": \"', (SELECT id FROM ".$t_prefix."object_types WHERE name = 'contact'), '\", \"include_common_cols\": \"true\"}'))
					ON DUPLICATE KEY UPDATE `name` = `name`;
				";
			}

			$upgrade_script .= "
				UPDATE `".$t_prefix."config_options` 
				SET `options` = CONCAT('{\"ot\": \"', (SELECT id FROM ".$t_prefix."object_types WHERE name = 'contact'), '\"}')
				WHERE `name` = 'contact_quickadd_inputs';
			";
		}

		if (version_compare($installed_version, '3.11.11.0-beta1') < 0) {
			if (!$this->checkValueExists($t_prefix . "config_options", "name", "show_inactive_users_on_filters", $this->database_connection)) {
				$upgrade_script .= "
    			INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`)
    			VALUES ('general', 'show_inactive_users_on_filters', '0', 'BoolConfigHandler', '0', '0', '', '');
			";
			}
		}

		if (version_compare($installed_version, '3.11.11.0-beta2') < 0) {
			if (!$this->checkValueExists($t_prefix . "contact_config_options", "name", "financials_widget_date_range", $this->database_connection)) {
				$upgrade_script .= "
    			INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
    			VALUES ('general', 'financials_widget_date_range', 'ytd', 'StringConfigHandler', '1', '0', '');
			";
			}

			if (!$this->checkValueExists($t_prefix . "contact_config_options", "name", "financials_widget_custom_from", $this->database_connection)) {
				$upgrade_script .= "
    			INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
    			VALUES ('general', 'financials_widget_custom_from', '', 'StringConfigHandler', '1', '0', '');
			";
			}

			if (!$this->checkValueExists($t_prefix . "contact_config_options", "name", "financials_widget_custom_to", $this->database_connection)) {
				$upgrade_script .= "
    			INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
    			VALUES ('general', 'financials_widget_custom_to', '', 'StringConfigHandler', '1', '0', '');
			";
			}

			if (!$this->checkValueExists($t_prefix . "contact_config_options", "name", "earned_value_widget_date_range", $this->database_connection)) {
				$upgrade_script .= "
    			INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
    			VALUES ('general', 'earned_value_widget_date_range', 'ytd', 'StringConfigHandler', '1', '0', '');
			";
			}

			if (!$this->checkValueExists($t_prefix . "contact_config_options", "name", "earned_value_widget_custom_from", $this->database_connection)) {
				$upgrade_script .= "
    			INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
    			VALUES ('general', 'earned_value_widget_custom_from', '', 'StringConfigHandler', '1', '0', '');
			";
			}

			if (!$this->checkValueExists($t_prefix . "contact_config_options", "name", "earned_value_widget_custom_to", $this->database_connection)) {
				$upgrade_script .= "
    			INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
    			VALUES ('general', 'earned_value_widget_custom_to', '', 'StringConfigHandler', '1', '0', '');
			";
			}

			if (!$this->checkValueExists($t_prefix . "contact_config_options", "name", "expenses_widget_date_range", $this->database_connection)) {
				$upgrade_script .= "
    			INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
    			VALUES ('general', 'expenses_widget_date_range', 'ytd', 'StringConfigHandler', '1', '0', '');
			";
			}

			if (!$this->checkValueExists($t_prefix . "contact_config_options", "name", "expenses_widget_custom_from", $this->database_connection)) {
				$upgrade_script .= "
    			INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
    			VALUES ('general', 'expenses_widget_custom_from', '', 'StringConfigHandler', '1', '0', '');
			";
			}

			if (!$this->checkValueExists($t_prefix . "contact_config_options", "name", "expenses_widget_custom_to", $this->database_connection)) {
				$upgrade_script .= "
    			INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
    			VALUES ('general', 'expenses_widget_custom_to', '', 'StringConfigHandler', '1', '0', '');
			";
			}

			if (!$this->checkValueExists($t_prefix . "contact_config_options", "name", "worked_hours_widget_date_range", $this->database_connection)) {
				$upgrade_script .= "
    			INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
    			VALUES ('general', 'worked_hours_widget_date_range', 'ytd', 'StringConfigHandler', '1', '0', '');
			";
			}

			if (!$this->checkValueExists($t_prefix . "contact_config_options", "name", "worked_hours_widget_custom_from", $this->database_connection)) {
				$upgrade_script .= "
    			INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
    			VALUES ('general', 'worked_hours_widget_custom_from', '', 'StringConfigHandler', '1', '0', '');
			";
			}

			if (!$this->checkValueExists($t_prefix . "contact_config_options", "name", "worked_hours_widget_custom_to", $this->database_connection)) {
				$upgrade_script .= "
    			INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`)
    			VALUES ('general', 'worked_hours_widget_custom_to', '', 'StringConfigHandler', '1', '0', '');
			";
			}
		}

		if (version_compare($installed_version, '3.11.12.0') < 0) {

			// Add uid column to events table
			if (!$this->checkColumnExists($t_prefix."project_events", "uid", $this->database_connection)) {
        		$upgrade_script .= "
					ALTER TABLE `".TABLE_PREFIX."project_events` ADD `uid` varchar(255) DEFAULT '';
				";
        	}
			// Add organizer column to events table
			if (!$this->checkColumnExists($t_prefix."project_events", "organizer_id", $this->database_connection)) {
        		$upgrade_script .= "
					ALTER TABLE `".TABLE_PREFIX."project_events` ADD `organizer_id` INT(10) UNSIGNED NOT NULL DEFAULT '0';
				";
				// Add default value to organizer column
				$upgrade_script .= "
					UPDATE `".TABLE_PREFIX."project_events` SET `organizer_id` = COALESCE((
						SELECT `created_by_id` FROM `".TABLE_PREFIX."objects` 
						WHERE `id` = `".TABLE_PREFIX."project_events`.`object_id`
						LIMIT 1
					), 0);
				";
        	}

			// Add ical_dtstamp column to events table
			if (!$this->checkColumnExists($t_prefix."project_events", "ical_dtstamp", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".TABLE_PREFIX."project_events` ADD `ical_dtstamp` varchar(255) DEFAULT '';
				";
			}
		}


		/**
		 * Update to 3.11.13.0
		 * 
		 * New config options to determine whether the dropdown list for selecting the type should be shown
		 * for the address, email, phone and website fields
		 */
		if (version_compare($installed_version, '3.11.13.0') < 0) {
			
			if (!$this->checkValueExists($t_prefix . "config_options", "name", "show_type_sel_on_address_field", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`)
					VALUES ('clients_and_contacts', 'show_type_sel_on_address_field', '0', 'BoolConfigHandler', '0', '100', '', '');
				";
			}
			if (!$this->checkValueExists($t_prefix . "config_options", "name", "show_type_sel_on_email_field", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`)
					VALUES ('clients_and_contacts', 'show_type_sel_on_email_field', '0', 'BoolConfigHandler', '0', '101', '', '');
				";
			}
			if (!$this->checkValueExists($t_prefix . "config_options", "name", "show_type_sel_on_phone_field", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`)
					VALUES ('clients_and_contacts', 'show_type_sel_on_phone_field', '0', 'BoolConfigHandler', '0', '102', '', '');
				";
			}
			if (!$this->checkValueExists($t_prefix . "config_options", "name", "show_type_sel_on_website_field", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`)
					VALUES ('clients_and_contacts', 'show_type_sel_on_website_field', '0', 'BoolConfigHandler', '0', '103', '', '');
				";
			}
		}


		if (version_compare($installed_version, '4.0.0.0-beta3') < 0) {
				$upgrade_script .= "
					UPDATE `".$t_prefix."config_options`
					SET `value` = '264653'
					WHERE `name` = 'brand_colors_head_font';
				";
		}

		if (version_compare($installed_version, '4.0.1.0-beta6') < 0) {
    		$upgrade_script .= "
				UPDATE `".$t_prefix."contacts` 
					SET `company_id` = (
						SELECT `object_id` FROM (
							SELECT `object_id`
							FROM `".$t_prefix."contacts` c2
							WHERE c2.is_company > 0
							ORDER BY c2.object_id ASC
							LIMIT 1
						) AS tmp_table
					)
					WHERE `user_type` > 0
					AND (`company_id` IS NULL OR `company_id` = 0);
    		";
		}

		if (version_compare($installed_version, '4.0.2.0') < 0) {

			if (!$this->checkValueExists($t_prefix . "contact_config_options", "name", "breadcrumb_member_count", $this->database_connection)) {
				$upgrade_script .= "
					UPDATE `".$t_prefix."contact_config_options`
					SET `default_value` = '3'
					WHERE `name` = 'breadcrumb_member_count';
				";
			}

			if (!$this->checkColumnExists($t_prefix."custom_properties", "filter_values_by", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."custom_properties` ADD `filter_values_by` VARCHAR(255) NOT NULL default '';
				";
			}
			if (!$this->checkColumnExists($t_prefix."custom_properties", "linked_to", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."custom_properties` ADD `linked_to` VARCHAR(255) NOT NULL default '';
				";
			}

			if (!$this->checkColumnExists($t_prefix."custom_properties", "decimal_digits", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE `".$t_prefix."custom_properties` ADD `decimal_digits` INT(10) NOT NULL default '2';
				";
			}

			// Fix timeslot object type, set as content_object
			$upgrade_script .= "
				UPDATE `".$t_prefix."object_types` SET `type` = 'content_object' WHERE `name` = 'timeslot';
			";

			if (!$this->checkValueExists($t_prefix . "config_options", "name", "move_email_on_server", $this->database_connection)) {
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`)
					VALUES ('mail module', 'move_email_on_server', '0', 'BoolConfigHandler', '0', '104', 'This will move the email on the server, if is trashed or untrashed on feng', '');
				";
			}
		}

		if (version_compare($installed_version, '4.0.3.0') < 0) {
			// Prevent duplicate object type names.
			// Remove duplicate rows keeping the one with the lowest id, then add UNIQUE index.
			$upgrade_script .= "
				DELETE FROM `".$t_prefix."object_types`
				WHERE `id` NOT IN (
					SELECT min_id FROM (
						SELECT MIN(`id`) AS min_id FROM `".$t_prefix."object_types` GROUP BY `name`
					) AS t
				);
			";
			// Add UNIQUE index on name column of object_types table to prevent duplicate object types
			$upgrade_script .= "
				ALTER TABLE `".$t_prefix."object_types`
				ADD UNIQUE `name` (`name`),
				DROP INDEX `name`;
			";

			// Add index to member_property_members to improve member list performance
			// (checked here because MySQL does not support ADD INDEX IF NOT EXISTS, only MariaDB does)
			if (!$this->checkKeyExists($t_prefix."member_property_members", "idx_property_assoc", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE ".$t_prefix."member_property_members
					ADD INDEX idx_property_assoc (property_member_id, association_id);
				";
			}

			// Add covering index for reverse-direction association joins in grouped member listing.
			// The optimizer needs (association_id, property_member_id, member_id) to avoid full
			// association scans when STRAIGHT_JOIN drives from fo_members as the outer loop.
			if (!$this->checkKeyExists($t_prefix."member_property_members", "idx_assoc_property_member", $this->database_connection)) {
				$upgrade_script .= "
					ALTER TABLE ".$t_prefix."member_property_members
					ADD INDEX idx_assoc_property_member (association_id, property_member_id, member_id);
				";
			}


		}

		if (version_compare($installed_version, '4.1.1.0') < 0) {
			// Widen contact_widget_options.value to TEXT so large JSON configs (e.g. widget column lists) are not truncated.
			$upgrade_script .= "
				ALTER TABLE `".$t_prefix."contact_widget_options` MODIFY `value` TEXT NOT NULL;
			";

			/**
			 * For widget options managed in the UI, set is_system=1
			 * so they don't appear in the dashboard configuration at user preferences.
			 */
			$upgrade_script .= "
				UPDATE `".$t_prefix."contact_widget_options`
				SET `is_system`='1'
				WHERE `contact_id`=0 AND
					`widget_name` IN ('earned_value_on_labor', 'estimated_worked_time', 'financials', 'evx_projects');
			";

			// Show the 'role' property as a checkbox option only for the contact card view info
			// setting, not for the quick-add inputs setting (role is a derived, non-editable value).
			$upgrade_script .= "
				UPDATE `".$t_prefix."config_options`
				SET `options` = CONCAT('{\"ot\": \"', (SELECT id FROM ".$t_prefix."object_types WHERE name = 'contact'), '\", \"include_common_cols\": \"true\", \"include_role\": \"true\"}')
				WHERE `name` = 'contact_quickadd_view_info';
			";
		}

		if (version_compare($installed_version, '4.1.2.0') < 0) {
			// Role-based default list-column configuration (applied to newly created users).
			// The table is populated with install-resolved defaults by core_dimensions data_changes.
			$upgrade_script .= "
				CREATE TABLE IF NOT EXISTS `".$t_prefix."role_default_list_config` (
				`role_id` int(10) unsigned NOT NULL default '0',
				`storage` varchar(20) NOT NULL,
				`name` varchar(100) NOT NULL,
				`value` MEDIUMTEXT NULL,
				PRIMARY KEY (`role_id`,`storage`,`name`)
				) ENGINE=InnoDB $default_charset;
			";
		}

		if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "tasksShowClosedSubtasksWithStatusFilter", $this->database_connection)) {
			$upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
				('task panel', 'tasksShowClosedSubtasksWithStatusFilter', '1', 'BoolConfigHandler', 0, 0, '');
			";
		} else {
			// Correct is_system for environments that ran an earlier version of this script
			// (which inserted it as a system option, hiding it from Edit preferences).
			$upgrade_script .= "
				UPDATE `".$t_prefix."contact_config_options` SET `is_system`=0 WHERE `name`='tasksShowClosedSubtasksWithStatusFilter';
			";
		}

		if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "tasksOrderSubtasksWithFilterCriteria", $this->database_connection)) {
			$upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
				('task panel', 'tasksOrderSubtasksWithFilterCriteria', '1', 'BoolConfigHandler', 0, 0, '')
				ON DUPLICATE KEY UPDATE name=name;
			";
		}

		if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "members_per_page", $this->database_connection)) {
			$upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
				('system', 'members_per_page', '50', 'IntegerConfigHandler', 1, 0, 'Hidden preference: members/projects listed per page in MemberManager')
				ON DUPLICATE KEY UPDATE name=name;
			";
		}

		if (!$this->checkValueExists($t_prefix."widgets", "name", "tasks", $this->database_connection)) {
			$upgrade_script .= "
				DELETE FROM `".$t_prefix."widgets` WHERE `name` = 'evx_tasks';
				INSERT INTO `".$t_prefix."widgets` (`name`,`title`,`plugin_id`,`path`,`default_options`,`default_section`,`default_order`,`icon_cls`) VALUES
				('tasks', 'tasks widget title', 0, '', '', 'top', 6, 'ico-task')
				ON DUPLICATE KEY UPDATE title=VALUES(title);

				DELETE FROM `".$t_prefix."contact_widget_options` WHERE `widget_name` = 'evx_tasks';
				INSERT INTO `".$t_prefix."contact_widget_options`
					(`contact_id`, `widget_name`, `member_type_id`, `option`, `value`, `config_handler_class`, `is_system`)
				VALUES
					(0, 'tasks', 0, 'limit', '10', '', 1)
				ON DUPLICATE KEY UPDATE `is_system`=1;
			";
		}

		if (!$this->checkValueExists($t_prefix."contact_widget_options", "widget_name", "activity_feed", $this->database_connection)) {
			$upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_widget_options`
					(`contact_id`, `widget_name`, `member_type_id`, `option`, `value`, `config_handler_class`, `is_system`)
				VALUES
					(0, 'activity_feed', 0, 'limit', '10', '', 1),
					(0, 'activity_feed', 0, 'show_time_entries', '1', '', 1)
				ON DUPLICATE KEY UPDATE `is_system`=1;
			";
		}

		if (!$this->checkValueExists($t_prefix."contact_config_options", "name", "show_subtasks_in_calendar", $this->database_connection)) {
			$upgrade_script .= "
				INSERT INTO `".$t_prefix."contact_config_options` (`category_name`, `name`, `default_value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`) VALUES
				('calendar panel', 'show_subtasks_in_calendar', '0', 'BoolConfigHandler', 0, 0, '')
				ON DUPLICATE KEY UPDATE name=name;
			";
		}

		// Custom properties of dimension object types (workspace/customer/project description, colour,
		// dates...) live in custom_properties since the member_custom_properties plugin update 16->17.
		// Installs that never had that plugin skipped it and still keep them in member_custom_properties,
		// where nothing serves them to the member lists and forms anymore. Move them over here.
		// Not tied to a version on purpose: it runs whenever such rows still exist and is idempotent.
		if (!$this->checkPluginInstalled('member_custom_properties', $t_prefix, $this->database_connection)
				&& $this->hasDimensionObjectMemberCustomProperties($t_prefix)) {
			$upgrade_script .= $this->getDimensionObjectMemberCustomPropertiesMigrationSql($t_prefix);
		}

		// ADD NEXT UPDATE SCRIPTS HERE

		if (version_compare($installed_version, '4.1.2.0-beta5') < 0) {
			if (!$this->checkValueExists($t_prefix . "config_options", "name", "notification_information_fields", $this->database_connection)) {
				$default_fields = '{"task":"name,assigned_to_contact_id,due_date,status,priority,classifications,description","milestone":"name,due_date,status,classifications,description","event":"name,start,duration,classifications,description","message":"name,classifications,description","weblink":"name,classifications,description","file":"name,classifications,description","contact":"name,classifications","company":"name,classifications","timeslot":"name,classifications,description","mail":"name,classifications"}';
				$upgrade_script .= "
					INSERT INTO `".$t_prefix."config_options` (`category_name`, `name`, `value`, `config_handler_class`, `is_system`, `option_order`, `dev_comment`, `options`) VALUES
					('mailing', 'notification_information_fields', '".$default_fields."', 'NotificationFieldsConfigHandler', '0', '0', 'Per object-type fields shown in notification emails', '')
					ON DUPLICATE KEY UPDATE `name` = `name`;
				";
			}
		}

		if (version_compare($installed_version, '4.2.0.0') < 0) {
			// contact_widget_options.config_handler_class is NOT NULL but had no default, unlike the
			// matching columns in config_options and contact_config_options. Inserts that leave it out
			// fail outright under STRICT_TRANS_TABLES. Set only the default so the column keeps its
			// existing type and collation.
			$upgrade_script .= "
				ALTER TABLE `".$t_prefix."contact_widget_options` ALTER COLUMN `config_handler_class` SET DEFAULT '';
			";
		}

		$upgrade_script .= "
			UPDATE `".$t_prefix."objects` SET `trashed_on` = '0000-00-00 00:00:00' WHERE `trashed_on` IS NULL;
			UPDATE `".$t_prefix."objects` SET `archived_on` = '0000-00-00 00:00:00' WHERE `archived_on` IS NULL;
		";

        
        if (!$this->checkColumnExists("".$t_prefix."dimension_member_associations", "allows_default_selection", $this->database_connection)) {
        	$upgrade_script .= "
				ALTER TABLE `".$t_prefix."dimension_member_associations` ADD `allows_default_selection` tinyint(1) unsigned NOT NULL;
			";
        }
		
		$upgrade_script .= "
				-- when we are done with required operations, we can revert back
				-- to the original sql_mode setting, from the value we saved
				SET @@sql_mode := @old_sql_mode ;
		";

		// Execute all queries
		if(!$this->executeMultipleQueries($upgrade_script, $total_queries, $executed_queries, $this->database_connection)) {
			$this->printMessage('Failed to execute DB schema transformations. MySQL said: ' . mysqli_error($this->database_connection), true);
			return false;
		}

		// Calculate after new columns added
		if (version_compare($installed_version, '3.11.1.0-rc1') < 0) {
			@set_time_limit(0);
			ini_set("memory_limit", "2G");
			// Calculate 'overall_worked_time_plus_subtasks' and 'total_time_estimate' for all tasks
			$max_depth_sql = "SELECT MAX(depth) as max_depth  FROM " .$t_prefix. "project_tasks;";
			$max_depth_row_res = mysqli_query($this->database_connection, $max_depth_sql);
			$max_depth_row = $max_depth_row_res ? mysqli_fetch_array($max_depth_row_res) : 0;
			$max_depth = $max_depth_row['max_depth'] ? $max_depth_row['max_depth'] : 0;

			while($max_depth >= 0){
				$tasks_query = "SELECT `object_id` FROM " .$t_prefix. "project_tasks WHERE `depth`='".$max_depth."';";
				$rows = mysqli_query($this->database_connection, $tasks_query);
				//echo implode($rows);
				if ($rows) {
					while ($row = mysqli_fetch_array($rows)) {
						$task_id = $row['object_id'];
						// 1. Calculate overall worked time plus subtasks
						// 1.a. Get worked time for task
						$worked_time_sql = "SELECT total_worked_time FROM ".$t_prefix."project_tasks WHERE object_id=".$task_id.";";
						$worked_time_row_res = mysqli_query($this->database_connection, $worked_time_sql);
						$worked_time_row = $worked_time_row_res ? mysqli_fetch_array($worked_time_row_res) : array();
						$overall_total_minutes = array_var($worked_time_row, 'total_worked_time', 0);
						// 1.b. Get worked time for subtasks
						$subtask_worked_sql = "SELECT SUM(overall_worked_time_plus_subtasks) as subtasks_worked_time 
						FROM ".$t_prefix."project_tasks pt 
						INNER JOIN ".$t_prefix."objects o ON o.id=pt.object_id 
						WHERE pt.parent_id=".$task_id." AND o.trashed_by_id=0 AND o.archived_by_id=0";
						$subtask_worked_time_row_res = mysqli_query($this->database_connection, $subtask_worked_sql);
						$subtask_worked_time_row = $subtask_worked_time_row_res ? mysqli_fetch_array($subtask_worked_time_row_res) : array();
						$subtasks_total_worked_minutes = array_var($subtask_worked_time_row, 'subtasks_worked_time', 0);
						$overall_total_minutes += $subtasks_total_worked_minutes;

						// 2. Calculate total time estimate
						// 2.a. Get time estimate for task
						$task_estimate_sql = "SELECT time_estimate FROM ".$t_prefix."project_tasks WHERE object_id=".$task_id.";";
						$task_estimate_row_res = mysqli_query($this->database_connection, $task_estimate_sql);
						$task_estimate_row = $task_estimate_row_res ? mysqli_fetch_array($task_estimate_row_res) : array();
						$total_task_estimate = array_var($task_estimate_row, 'time_estimate', 0);
						// 2.b. Get time estimate for subtasks
						$subtask_estimate_sql = "SELECT SUM(total_time_estimate) as subtasks_estimate
						FROM ".$t_prefix."project_tasks pt
						INNER JOIN ".$t_prefix."objects o ON o.id=pt.object_id
						WHERE pt.parent_id=".$task_id." AND o.trashed_by_id=0 AND o.archived_by_id=0";
						$subtask_estimate_row_res = mysqli_query($this->database_connection, $subtask_estimate_sql);
						$subtask_estimate_row = $subtask_estimate_row_res ? mysqli_fetch_array($subtask_estimate_row_res) : array();
						$subtasks_total_estimate = array_var($subtask_estimate_row, 'subtasks_estimate', 0);
						$total_task_estimate += $subtasks_total_estimate;

						// 3. Update task
						$update_task_sql = "UPDATE ".TABLE_PREFIX."project_tasks SET overall_worked_time_plus_subtasks=".$overall_total_minutes.", total_time_estimate=".$total_task_estimate." WHERE object_id=".$task_id.";\n";

						mysqli_query($this->database_connection, $update_task_sql);
					}
				}
				$max_depth--;	
			}
        }

		if (version_compare($installed_version, '3.11.4.8') < 0) {
			@set_time_limit(0);
			ini_set("memory_limit", "2G");

			// Calculate 'remaining_time' and 'total_remaining_time' for all tasks using SQL
			$update_task_sql = "UPDATE ".TABLE_PREFIX."project_tasks ";
			$update_task_sql .= "SET remaining_time=CAST(time_estimate as SIGNED)-CAST(total_worked_time as SIGNED), "; 
			$update_task_sql .= "total_remaining_time=CAST(total_time_estimate as SIGNED)-CASt(overall_worked_time_plus_subtasks as SIGNED);";
			mysqli_query($this->database_connection, $update_task_sql);
		}

		$this->printMessage("Database schema transformations executed (total queries: $total_queries)");

		$this->printMessage('Feng Office has been upgraded. You are now running Feng Office '.$this->getVersionTo().' Enjoy!');

		tpl_assign('additional_steps', $additional_upgrade_steps);

	} // execute

	/**
	 * Tells whether member_custom_properties still holds properties of dimension object types that the
	 * migration below can move (only rows with a code are migrated).
	 *
	 * @param string $t_prefix Table prefix
	 * @return boolean
	 */
	function hasDimensionObjectMemberCustomProperties($t_prefix) {
		if (!$this->checkTableExists($t_prefix."member_custom_properties", $this->database_connection)) return false;
		$res = mysqli_query($this->database_connection, "SELECT mcp.id FROM `".$t_prefix."member_custom_properties` mcp
			INNER JOIN `".$t_prefix."object_types` ot ON ot.id = mcp.object_type_id
			WHERE ot.`type` = 'dimension_object' AND mcp.code <> '' LIMIT 1");
		while ($res && ($row = mysqli_fetch_array($res))) {
			return true;
		}
		return false;
	}

	/**
	 * Builds the queries that move the custom properties of dimension object types, and their values,
	 * from member_custom_properties to custom_properties. This mirrors member_custom_properties_update_16_17
	 * for installs that don't have that plugin.
	 *
	 * Only properties with a code are migrated (the special ones such as description_special or
	 * color_special and the ones defined by plugins such as start_date); a property is matched to an
	 * existing custom property of the same object type by that code alone, never by name, so a custom
	 * property an admin created by hand is never merged into. Member properties without a code are left
	 * untouched. References from property groups and reports are remapped to the new ids and the migrated
	 * member rows are removed, so running it again is harmless.
	 *
	 * @param string $t_prefix Table prefix
	 * @return string SQL statements separated by ';'
	 */
	function getDimensionObjectMemberCustomPropertiesMigrationSql($t_prefix) {
		$dim_obj_types_sql = "SELECT id FROM `".$t_prefix."object_types` WHERE `type` = 'dimension_object'";
		$cp_match_sql = "cp.object_type_id = mcp.object_type_id AND cp.code = mcp.code AND mcp.code <> ''";

		$show_in_lists_col = "";
		$show_in_lists_val = "";
		if ($this->checkColumnExists($t_prefix."custom_properties", "show_in_lists", $this->database_connection)) {
			$show_in_lists_col = ", show_in_lists";
			$show_in_lists_val = $this->checkColumnExists($t_prefix."member_custom_properties", "show_in_lists", $this->database_connection) ? ", mcp.show_in_lists" : ", mcp.visible_by_default";
		}

		$sql = "
			INSERT INTO `".$t_prefix."custom_properties` (object_type_id, name, `type`, description, `values`, default_value, is_required, is_multiple_values, property_order, visible_by_default, code, is_special, is_disabled$show_in_lists_col)
			SELECT mcp.object_type_id, mcp.name, mcp.`type`, mcp.description, mcp.`values`, mcp.default_value, mcp.is_required, mcp.is_multiple_values, mcp.property_order, mcp.visible_by_default, mcp.code, mcp.is_special, mcp.is_disabled$show_in_lists_val
			FROM `".$t_prefix."member_custom_properties` mcp
			WHERE mcp.object_type_id IN ($dim_obj_types_sql) AND mcp.code <> ''
			AND NOT EXISTS (SELECT cp.id FROM `".$t_prefix."custom_properties` cp WHERE $cp_match_sql);

			INSERT INTO `".$t_prefix."custom_property_values` (object_id, custom_property_id, `value`)
			SELECT m.object_id, cp.id, mcpv.`value`
			FROM `".$t_prefix."member_custom_property_values` mcpv
			INNER JOIN `".$t_prefix."member_custom_properties` mcp ON mcp.id = mcpv.custom_property_id
			INNER JOIN `".$t_prefix."members` m ON m.id = mcpv.member_id AND m.object_id > 0
			INNER JOIN `".$t_prefix."custom_properties` cp ON $cp_match_sql
			WHERE mcp.object_type_id IN ($dim_obj_types_sql)
			AND NOT EXISTS (SELECT cpv.id FROM `".$t_prefix."custom_property_values` cpv WHERE cpv.object_id = m.object_id AND cpv.custom_property_id = cp.id);
		";

		if ($this->checkTableExists($t_prefix."property_group_properties", $this->database_connection)) {
			$sql .= "
			UPDATE `".$t_prefix."property_group_properties` pgp
			INNER JOIN `".$t_prefix."property_groups` pg ON pg.id = pgp.group_id
			INNER JOIN `".$t_prefix."member_custom_properties` mcp ON mcp.object_type_id = pg.object_type_id AND pgp.property_id REGEXP '^[0-9]+$' AND pgp.property_id = mcp.id
			INNER JOIN `".$t_prefix."custom_properties` cp ON $cp_match_sql
			SET pgp.property_id = cp.id
			WHERE mcp.object_type_id IN ($dim_obj_types_sql);
			";
		}

		$sql .= "
			UPDATE `".$t_prefix."reports` r
			INNER JOIN `".$t_prefix."member_custom_properties` mcp ON mcp.object_type_id = r.report_object_type_id AND r.order_by REGEXP '^[0-9]+$' AND r.order_by = mcp.id
			INNER JOIN `".$t_prefix."custom_properties` cp ON $cp_match_sql
			SET r.order_by = cp.id
			WHERE mcp.object_type_id IN ($dim_obj_types_sql);

			UPDATE `".$t_prefix."report_columns` rc
			INNER JOIN `".$t_prefix."reports` r ON r.object_id = rc.report_id
			INNER JOIN `".$t_prefix."member_custom_properties` mcp ON mcp.object_type_id = r.report_object_type_id AND mcp.id = rc.custom_property_id
			INNER JOIN `".$t_prefix."custom_properties` cp ON $cp_match_sql
			SET rc.custom_property_id = cp.id
			WHERE rc.custom_property_id > 0 AND mcp.object_type_id IN ($dim_obj_types_sql);

			UPDATE `".$t_prefix."report_conditions` rc
			INNER JOIN `".$t_prefix."reports` r ON r.object_id = rc.report_id
			INNER JOIN `".$t_prefix."member_custom_properties` mcp ON mcp.object_type_id = r.report_object_type_id AND mcp.id = rc.custom_property_id
			INNER JOIN `".$t_prefix."custom_properties` cp ON $cp_match_sql
			SET rc.custom_property_id = cp.id
			WHERE rc.custom_property_id > 0 AND mcp.object_type_id IN ($dim_obj_types_sql);

			DELETE FROM `".$t_prefix."member_custom_properties` WHERE object_type_id IN ($dim_obj_types_sql) AND code <> '';

			DELETE FROM `".$t_prefix."member_custom_property_values` WHERE custom_property_id NOT IN (SELECT id FROM `".$t_prefix."member_custom_properties`);
		";

		return $sql;
	}

} // PaellaUpgradeScript
