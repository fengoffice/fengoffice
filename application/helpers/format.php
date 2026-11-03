<?php

  /**
  * Format filesize
  *
  * @access public
  * @param integer $in_bytes Site in bytes
  * @return string
  */
  function format_filesize($in_bytes) {
    $units = array(
      'TB' => 1099511627776,
      'GB' => 1073741824,
      'MB' => 1048576,
      'kb' => 1024,
      //0 => 'bytes'
    ); // array
    
    // Loop units bigger than byte
    foreach($units as $current_unit => $unit_min_value) {
      if($in_bytes >= $unit_min_value) {
        $formated_number = number_format($in_bytes / $unit_min_value, 2);
        
        while(str_ends_with($formated_number, '0')) $formated_number = substr($formated_number, 0, strlen($formated_number) - 1); // remove zeros from the end
        if(str_ends_with($formated_number, '.')) $formated_number = substr($formated_number, 0, strlen($formated_number) - 1); // remove dot from the end
        
        return $formated_number . ' ' . $current_unit;
      } // if
    } // foreach
    
    // Bytes?
    return $in_bytes . ' bytes';
    
  } // format_filesize
  
  /**
  * Return formated datetime
  *
  * @access public
  * @param DateTimeValue $value If value is not instance of DateTime object new DateTime
  *   object will be created with $value as its constructor param
  * @param string $format If $format is NULL default datetime format will be used
  * @param float $timezone Timezone, if NULL it will be autodetected (by currently logged user if we have it)
  * @return string
  */
  function format_datetime($value = null, $format = null, $timezone = null) {
    if(is_null($timezone) && function_exists('logged_user') && (logged_user() instanceof Contact)) {
      $timezone = logged_user()->getUserTimezoneHoursOffset();
    } // if
    $datetime = $value instanceof DateTimeValue ? $value : new DateTimeValue($value);
    if ($format){
    	$l = new Localization();
    	$l->setDateTimeFormat($format);
    }else{
    	$l = Localization::instance();
    	$formatTime = user_config_option('time_format_use_24') ? 'G:i' : 'g:i A';
    	$format = user_config_option('date_format').' '.$formatTime;   	
    	$l->setDateTimeFormat($format);
    }	
    return $l->formatDateTime($datetime, $timezone);
  } // format_datetime
  
  /**
  * Return formated date
  *
  * @access public
  * @param DateTimeValue $value If value is not instance of DateTime object new DateTime
  *   object will be created with $value as its constructor param
  * @param string $format If $format is NULL default date format will be used
  * @param float $timezone Timezone, if NULL it will be autodetected (by currently logged user if we have it)
  * @return string
  */
  function format_date($value = null, $format = null, $timezone = null) {
    if(is_null($timezone) && function_exists('logged_user') && (logged_user() instanceof Contact)) {
      $timezone = logged_user()->getUserTimezoneHoursOffset();
    } // if
    $datetime = $value instanceof DateTimeValue ? $value : new DateTimeValue($value);
    if ($format){
    	$l = new Localization();
    	$l->setDateFormat($format);
    }else{
    	$l = Localization::instance();
    	$format = user_config_option('date_format');
    	$l->setDateTimeFormat($format);
    }
    return $l->formatDate($datetime, $timezone);
  } // format_date


  /**
  * Return formated date based on object
  *
  * @access public
  * @param DateTimeValue $value If value is not instance of DateTime object new DateTime
  *   object will be created with $value as its constructor param
  * @param string $format If $format is NULL default date format will be used
  * @param float $timezone Timezone, if NULL it will be autodetected (by currently logged user if we have it)
  * @return string
  */
  function format_date_using_object($value = null, $format = null, $timezone = null, $object_type_id = null, $column = null) {
	$ot = ObjectTypes::instance()->findById($object_type_id);
	$object_name = $ot->getHandlerClass();

	$obj = new $object_name();
	$column_type = $obj->getColumnType($column);

	if ($column_type == DATA_TYPE_DATE) {
		$format = format_date($value, $format, 0);
	} else {
		$format = format_date($value, $format, $timezone);
	}
	return $format;

  } // format_date_using_object
  
  /**
  * Return descriptive date
  *
  * @param DateTimeValue $value If value is not instance of DateTime object new DateTime
  *   object will be created with $value as its constructor param
  * @param float $timezone Timezone, if NULL it will be autodetected (by currently logged user if we have it)
  * @return string
  */
  function format_descriptive_date($value = null, $timezone = null) {
    if(is_null($timezone) && function_exists('logged_user') && (logged_user() instanceof Contact)) {
      $timezone = logged_user()->getUserTimezoneHoursOffset();
    } // if
    $datetime = $value instanceof DateTimeValue ? $value : new DateTimeValue($value);
    return Localization::instance()->formatDescriptiveDate($datetime, $timezone);
  } // format_descriptive_date
  
  /**
  * Return formated time
  *
  * @access public
  * @param DateTime $value If value is not instance of DateTime object new DateTime
  *   object will be created with $value as its constructor param
  * @param string $format If $format is NULL default time format will be used
  * @param float $timezone Timezone, if NULL it will be autodetected (by currently logged user if we have it)
  * @return string
  */
  function format_time($value = null, $format = null, $timezone = null) {
    if(is_null($timezone) && function_exists('logged_user') && (logged_user() instanceof Contact)) {
      $timezone = logged_user()->getUserTimezoneHoursOffset();
    } // if
    $datetime = $value instanceof DateTimeValue ? $value : new DateTimeValue($value);
    //if (!$format) $format = user_config_option('time_format_use_24') ? 'G:i' : 'g:i A';
    if ($format) {
    	$l = new Localization();
    	$l->setTimeFormat($format);
    } else {
    	$l = Localization::instance();
    	$format = user_config_option('time_format_use_24') ? 'G:i' : 'g:i A';
    	$l->setTimeFormat($format);
    }
    return $l->formatTime($datetime, $timezone);
  } // format_time

function friendly_date(DateTimeValue $date, $timezone = null) {
	if ($timezone == null) {
		$timezone = logged_user()->getUserTimezoneHoursOffset();
	}
	
	//TODO: 7 days before: "Dom at 13:43", older: "Oct, 06 at 15:20"
	$dateControl = new DateTimeValue($date->getTimestamp()+$timezone*3600);	
	if ($date->isToday()) {
		$now = DateTimeValueLib::now();
		$diff = DateTimeValueLib::get_time_difference($date->getTimestamp(), $now->getTimestamp());
		if ($diff['hours'] == 0) {
			if ($diff['minutes'] >= 0)
				return lang('minutes ago', $diff['minutes']);
			else
				return format_descriptive_date($date);
		} else if ($diff['hours'] > 0) {
			return lang('about hours ago', round($diff['hours'] + ($diff['minutes'] > 30 ? 1 : 0)));
		} else {
			return format_descriptive_date($date);
		}
	} else if ($dateControl->isYesterday()) {
		return lang('yesterday at', format_time($date));
	} else {
		$now = DateTimeValueLib::now();
		$diff = DateTimeValueLib::get_time_difference($date->getTimestamp(), $now->getTimestamp());
		if ($diff['days'] < 7) {
			return lang('day at', Localization::dateByLocalization("D", $dateControl->getTimestamp()), format_time($date));
		} else if ($now->getYear() != $date->getYear()) {
			return lang('day at', Localization::dateByLocalization("M d, Y", $dateControl->getTimestamp()), format_time($date));
		} else {
			return lang('day at', Localization::dateByLocalization("M, d", $dateControl->getTimestamp()), format_time($date));
		}
	}
}


function formatToDateTimeValue($value){
	if ($value == '' || $value == '--') return '';
	$user_date_format = user_config_option('date_format');
	$time_format = user_config_option('time_format_use_24') ? 'G:i' : 'g:i A';
	$value = DateTimeValueLib::dateFromFormatAndString("$user_date_format $time_format", $value);
	return $value;
}


/**
 * truncate string and add ellipsis
 *
 * Type:     modifier<br>
 * Name:     mb_truncate<br>
 * Purpose:  Truncate a string to a certain length if necessary,
 *           optionally splitting in the middle of a word, and
 *           appending the $etc string or inserting $etc into the middle.
 *           This version also supports multibyte strings.
 * @link http://smarty.php.net/manual/en/language.modifier.truncate.php
 *          truncate (Smarty online manual)
 * @author   Guy Rutenberg <guyrutenberg@gmail.com> based on the original 
 *           truncate by Monte Ohrt <monte at ohrt dot com>
 * @param string
 * @param integer
 * @param string
 * @param string
 * @param boolean
 * @param boolean
 * @return string
 */
function truncate($string, $length, $etc = '...', $charset='UTF-8',
                                  $break_words = false, $middle = false)
{
    if ($length == 0)
        return '';
    
 		$len = utf8_strlen($string);
 		$lenetc = utf8_strlen($etc);
    
    if ($len > $length) {
        $length -= min($length, $lenetc);
        if (!$break_words && !$middle) {
        	
            $string = preg_replace('/\s+?(\S+)?$/', '', utf8_substr($string, 0, $length+1, $charset));
        	
        }
        if(!$middle) {
        	
            return utf8_substr($string, 0, $length, $charset) . $etc;
        	
        } else {
        	
            return utf8_substr($string, 0, $length/2, $charset) . $etc . utf8_substr($string, -$length/2, $charset);
        	
        }
    } else {
        return $string;
    }
}

function date_format_tip($format) {
	$traductions = array('d' => 'dd', 'D' => lang('sunday short'), 'j' => 'd', 'l' => lang('sunday'), 'N' => 'w', 'S' => 'st', 
					'w' => 'w', 'z' => 'dy', 'W' => 'W', 'F' => lang('month 1'), 'm' => 'mm', 'M' => substr(lang('month 1'),0,3),
					'n' => 'm', 't' => '', 'L' => '', 'o' => 'yyyy', 'Y' => 'yyyy', 'y' => 'yy',
					'a' => 'am', 'A' => 'AM', 'B' => '000', 'g' => 'h', 'G' => 'h', 'h' => 'hh', 'H' => 'hh', 'i' => 'mm', 
					's' => 'ss', 'u' => 'uuuuu', 'e' => 'GMT', 'I' => '', 'O' => '+hhmm', 'P' => '+hh:mm', 'T' => 'EST', 
					'Z' => 'ssss', 'c' => 'ISO date', 'r' => 'Thu, 21 Dec 2000 16:01:07 +0200', 'U' => 'ssss');
	
	$formatChars = array_keys($traductions);
	$result = '';
	$i = 0;
	while ($i < strlen($format)) {
		$char = $format[$i++];
		if (in_array($char, $formatChars)) $result .= $traductions[$char];
		else $result .= $char;
	}
	
	return $result;
}

function format_time_diff_to_print_in_list($minutes) {
	$formatted_time = str_replace(',',',<br>',DateTimeValue::FormatTimeDiff(new DateTimeValue(0), new DateTimeValue($minutes * 60), 'hm', 60));
    return $formatted_time;
}

	function format_time_column_value($value, $format=null) {
		if ($format == null) {
			$format = user_config_option('report_time_colums_display');
		}

		$value = floatval($value);
		$is_negative = $value < 0;
		if ($is_negative) $value = abs($value);

		$formatted = '';
		switch ($format) {
			case 'seconds': $formatted = $value * 60; break;
			case 'minutes': $formatted = $value; break;
			case 'hours': $formatted = number_format((int)$value / 60, 2); break;
			case 'hh:mm':
		
				$formatted = sprintf('%02d', intval($value / 60)).':'.sprintf('%02d', $value % 60);
		
				break;
			default:
				$formatted = '';
				if (!is_numeric($value)) {
					$formatted = $value;
				} else if($value > 0) {
					$formatted = DateTimeValue::FormatTimeDiff(new DateTimeValue(0), new DateTimeValue($value * 60), 'hm', 60);
				}
				break;
		}

		if ($is_negative) $formatted = '-'.$formatted;

		return $formatted;
	}


	function format_value_to_print($col, $value, $type, $obj_type_id, $textWrapper='', $dateformat='Y-m-d', $tz_offset=null,$is_gruped = false, $setDateTimeAsDate = false) {
		$is_time_column = false;

		// Used when needs to display conditions on report conditions, without time format
		if($setDateTimeAsDate && $type == DATA_TYPE_DATETIME ) $type = DATA_TYPE_DATE;
		
		$ot = ObjectTypes::instance()->findById($obj_type_id);
		if ($ot instanceof ObjectType && $ot->getHandlerClass() != '') {
			eval('$manager = '.$ot->getHandlerClass()."::instance();");
			if ($manager) {
				
				$time_cols = $manager->getTimeColumns();

				Hook::fire('additional_column_timeslots',array('ot'=>$ot),$time_cols);

				if (in_array($col, $time_cols)) {
					$format = user_config_option('report_time_colums_display');
					$is_time_column = true;

                    if ($ot->getName() == 'timeslot' && $col == 'subtract') {
                        $value = round($value/60);
                    }
                    if ($ot->getName() == 'timeslot' && ($col == 'time_estimate' || $col == 'bill_total_price' || $col == 'bill_total_cost') && !$is_gruped) { // don't show value per line, only in totals
                        $value = '--';
                    }
                    // apply config option format only for reports
                    if (array_var($_GET,'c') != 'reporting' && array_var($_GET,'c') != 'excel_export') {
                    	$format = 'friendly';
                    }
                    $formatted = format_time_column_value($value, $format);
				}
			}
		}
		if (!$is_time_column) {
		  $type = strtoupper($type);
		  switch ($type) {
			case DATA_TYPE_STRING: 
				if(preg_match(EMAIL_FORMAT, strip_tags($value))){
					$formatted = strip_tags($value);
				}else{					
					if ($col == 'is_user') {
						$formatted = ($value == 1 ? lang('yes') : lang('no'));
					} else if ($ot instanceof ObjectType && $ot->getName() == 'invoice' && $col == 'status') {
						$formatted = lang($value);
					} else if ($col == 'customer_rut') {
						$formatted = strval($value);
					}
					else {
						$value = trim($value);
						if (strpos($value, "\xA0") !== false) $value = str_replace('\xA0', ' ', $value);
						$value = utf8_safe($value);
						$formatted = $textWrapper . $value . $textWrapper;
					}
				}
				break;
			case DATA_TYPE_INTEGER:
				if ($col == 'priority'){
					switch($value){
					case 100:
						$formatted = lang('low priority'); 
						break;
					case 200:
						$formatted = lang('normal priority');
						break;
					case 300:
						$formatted = lang('high priority');
						break;
					case 400:
						$formatted = lang('urgent priority');
						break;
					default: $formatted = clean($value);
					}
					
				} else{
					$formatted = clean($value);
				}
				break;
			case DATA_TYPE_BOOLEAN:
				
				if(!is_numeric($value) && $value != '' && $value != '1') {
					// if the boolean value is already formatted keep it as it is
					$formatted = $value;
				}else if ($value == 1){
					$formatted = lang('yes');
			    /*}else if($value == -1){
					$formatted = lang('no');*/
			    }else{
			        $formatted = lang('no');
			    }			    
				break;
			case DATA_TYPE_OBJECT:
				$content_object = Objects::findObject($value);
				if ($content_object instanceof ContentDataObject) {
					$formatted = $content_object->getName();
				} else {
					// the value is not the id of an existing object, leave the cell empty ('--' is
					// added below). Without this $formatted stays undefined and the notice ends up
					// printed inside the cell.
					$formatted = '';
				}
				break;
			case DATA_TYPE_DATE:
				if ($value instanceof DateTimeValue) {
					$formatted = $value->format("$dateformat");
				} else if (!empty($value)) { 
					if (str_ends_with($value, "00:00:00")) $dateformat .= " H:i:s";
					try {
                        $date_format = user_config_option('date_format');
						$dtVal = DateTimeValueLib::dateFromFormatAndString($date_format, $value);
					} catch (Exception $e) {
						$formatted = $value;						
					}
					if (!isset($formatted)) {
						if ($dtVal->getTimestamp() > 0) $formatted = format_date($dtVal, $dateformat,0);
					}
				} else $formatted = '';
				break;
			case DATA_TYPE_DATETIME:
				$time_format = user_config_option('time_format_use_24') ? 'G:i' : 'g:i A';
				if ($value instanceof DateTimeValue) {
					$formatted = $value->format("$dateformat $time_format");
				} else if (!empty($value)) {
					try {
						$dtVal = DateTimeValueLib::dateFromFormatAndString("$dateformat $time_format", $value);
					} catch (Exception $e) {
						$formatted = $value;
					}
					if ($dtVal instanceof DateTimeValue && $dtVal->getTimestamp() > 0) {
						if ($obj_type_id == ProjectEvents::instance()->getObjectTypeId() || $obj_type_id == ProjectTasks::instance()->getObjectTypeId()) {
							if (is_null($tz_offset) && logged_user() instanceof Contact) {
								$tz_offset = logged_user()->getUserTimezoneValue();
							}
							$dtVal->advance($tz_offset, true);
						}
						if ($obj_type_id == ProjectEvents::instance()->getObjectTypeId() && ($col == 'start'|| $col == 'duration')) $formatted = format_datetime($dtVal);
						else $formatted = format_datetime($dtVal, null, 0);
					}
				} else $formatted = '';
				break;
			default: $formatted = $value;
		  }
		}
		if($formatted == ''){
			$formatted = '--';
		}
		
		return $formatted;
	}


function get_format_value_to_header($col, $obj_type_id)
{
    $formatted = '';
    $ot = ObjectTypes::instance()->findById($obj_type_id);
    if ($ot instanceof ObjectType && $ot->getHandlerClass() != '') {
        eval('$manager = ' . $ot->getHandlerClass() . "::instance();");
        if ($manager) {

            $time_cols = $manager->getTimeColumns();

            Hook::fire('additional_column_timeslots', array('ot' => $ot), $time_cols);

            if (in_array($col, $time_cols)) {
                $format = user_config_option('report_time_colums_display');

                switch ($format) {
                    case 'seconds':
                        $formatted = '';
                        break;
                    case 'minutes':
                        $formatted = '';
                        break;
                    case 'hours':
                        $formatted = '';
                        break;
                    case 'hh:mm':
                        $formatted = '(hh:mm)';
                        break;
                    default:
                        $formatted = '';
                        break;
                }
            }
        }
    }
    return $formatted;
}

/**
 * Parse a raw address custom property value (type|street|city|state|country|zip).
 *
 * @param string $raw_value
 * @return array|null Parsed address parts, or null when there is no meaningful location data
 */
function parse_address_custom_property_value($raw_value) {
	if ($raw_value === null || trim($raw_value) === '') {
		return null;
	}

	$values = str_replace("\|", "%%_PIPE_%%", $raw_value);
	$exploded = explode("|", $values);
	foreach ($exploded as &$v) {
		$v = str_replace("%%_PIPE_%%", "|", $v);
		$v = escape_character($v);
	}
	unset($v);

	$street = trim(array_var($exploded, 1, ''));
	$city = trim(array_var($exploded, 2, ''));
	$state = trim(array_var($exploded, 3, ''));
	$country = trim(array_var($exploded, 4, ''));
	$zip_code = trim(array_var($exploded, 5, ''));
	$country_name = $country !== '' ? CountryCodes::getCountryNameByCode($country) : '';

	if ($street === '' && $city === '' && $state === '' && $zip_code === '') {
		return null;
	}

	return array(
		'address_type' => array_var($exploded, 0, ''),
		'street' => $street,
		'city' => $city,
		'state' => $state,
		'country' => $country,
		'country_name' => $country_name,
		'zip_code' => $zip_code,
	);
}

/**
 * Format a raw address custom property value for display.
 *
 * @param string $raw_value
 * @param string $format one_line|short|long|object_listing|raw_parts
 * @return string|array
 */
function format_address_custom_property_value($raw_value, $format = 'one_line') {
	$parts = parse_address_custom_property_value($raw_value);
	if (!$parts) {
		return $format === 'raw_parts' ? null : '';
	}

	if ($format === 'raw_parts') {
		return $parts;
	}

	$street = $parts['street'];
	$city = $parts['city'];
	$state = $parts['state'];
	$zip_code = $parts['zip_code'];
	$country_name = $parts['country_name'];

	if ($format === 'short') {
		$line = $street;
		if ($street !== '' && $city !== '') {
			$line .= ', ' . $city;
		} elseif ($city !== '') {
			$line = $city;
		}
		return $line;
	}

	if ($format === 'long') {
		$lines = array();
		if ($street !== '') {
			$lines[] = $street;
		}
		$line_2 = $city;
		if ($state !== '') {
			$line_2 .= ($line_2 !== '' ? ', ' : '') . $state;
		}
		if ($zip_code !== '') {
			$line_2 .= ($line_2 !== '' ? ' ' : '') . $zip_code;
		}
		if ($line_2 !== '') {
			$lines[] = $line_2;
		}
		return implode("\n", $lines);
	}

	if ($format === 'object_listing') {
		$tmp = array();
		if ($city !== '') $tmp[] = $city;
		if ($state !== '') $tmp[] = $state;
		if ($zip_code !== '') $tmp[] = $zip_code;
		if ($country_name !== '') $tmp[] = $country_name;
		return ($street === '' ? '' : nl2br($street . "\n")) . implode(' - ', $tmp);
	}

	$tmp = array();
	if ($street !== '') $tmp[] = $street;
	if ($city !== '') $tmp[] = $city;
	if ($state !== '') $tmp[] = $state;
	if ($zip_code !== '') $tmp[] = $zip_code;
	if ($country_name !== '') $tmp[] = $country_name;
	return implode(' - ', $tmp);
}

/**
 * Resolve a custom property definition for a member.
 *
 * @param Member $member
 * @param int|string $cp_id
 * @return CustomProperty|MemberCustomProperty|null
 */
function get_custom_property_for_member(Member $member, $cp_id) {
	$object_type = ObjectTypes::instance()->findById($member->getObjectTypeId());
	if (!$object_type) {
		return null;
	}
	if ($object_type->getType() == 'dimension_group') {
		if (Plugins::instance()->isActivePlugin('member_custom_properties')) {
			return MemberCustomProperties::getCustomProperty($cp_id);
		}
	} else {
		return CustomProperties::getCustomProperty($cp_id);
	}
	return null;
}

/**
 * Format a custom property value for use in member display names.
 *
 * @param CustomProperty|MemberCustomProperty|null $cp
 * @param string $value
 * @return string
 */
function format_custom_property_value_for_display_name($cp, $value) {
	if (!$cp || $value === '') {
		return $value;
	}
	if ($cp->getType() == 'address') {
		return format_address_custom_property_value($value, 'one_line');
	}
	return $value;
}

	function get_custom_property_value_for_listing($cp, $obj, $cp_vals=null, $raw_data=false, $options=array()) {
		$object_id = $obj instanceof ContentDataObject ? $obj->getId() : $obj;
		
		if (is_null($cp_vals)) {
			$cp_vals = CustomPropertyValues::getCustomPropertyValues($object_id, $cp->getId());
			
			$cpv = null;
			Hook::fire('override_custom_property_value', array('cp' => $cp, 'object' => $obj, 'options' => $options), $cpv);
			if (!is_null($cpv)) {
				if (isset($cpv->cp_type)) {
					$cp->original_cp_type = $cp->getType();
					$cp->setType($cpv->cp_type);
				}
				$cp_vals = array($cpv);
			}
			
		}
		$val_to_show = "";
		if ($raw_data && $cp->getType() == 'address') {
			$val_to_show = array();
		}
		
		if ($cp->getType() == 'table') {
			
			$rows = array();
			$cpvs = CustomPropertyValues::getCustomPropertyValues($object_id, $cp->getId());
			foreach ($cpvs as $cpval) {
				$row = array();
				$values = str_replace("\|", "%%_PIPE_%%", $cpval->getValue());
				$exploded = explode("|", $values);
				foreach ($exploded as &$v) {
					$v = str_replace("%%_PIPE_%%", "|", $v);
					$v = escape_character($v);
					if (trim($v) != "") $row[] = $v;
				}
				$rows[] = $row;
			}
			
			if (array_var($options, 'table_html')) {
				tpl_assign('cp', $cp);
				tpl_assign('rows', $rows);
				$formatted = tpl_fetch(get_template_path('table_cp_view', 'custom_properties'));
			} else {
				$formatted = "";
				foreach ($rows as $row) {
					$formatted .= ($formatted == "" ? "" : " - ") . implode(', ', $row);
				}
			}
				
			$val_to_show .= $formatted;
			
		} else {
			
			foreach ($cp_vals as $cp_val) {
				if (in_array($cp->getType(), array('contact', 'user')) && $cp_val instanceof CustomPropertyValue) {
					// empty references ('' or 0) never match a contact; skip the lookup (the ORM does not cache misses)
					$cp_contact_id = $cp_val->getValue();
					$cp_contact = $cp_contact_id === null || $cp_contact_id === '' || $cp_contact_id === '0' || $cp_contact_id === 0 ? null : Contacts::instance()->findById($cp_contact_id);
					if ($cp_contact instanceof Contact) {
						$cp_val->setValue($cp_contact->getObjectName());
					} else {
						$cp_val->setValue("");
					}
				}
				
				if ($cp->getType() == 'boolean' && $cp_val instanceof CustomPropertyValue) {
					$cp_val->setValue(format_boolean_cp_value_for_display($cp_val->getValue()));
				}
				
				if ($cp->getType() == 'list' && $cp->getIsSpecial() && $cp_val instanceof CustomPropertyValue) {
					$cp_list_values = explode(',', $cp->getValues());
					if (in_array($cp_val->getValue(), $cp_list_values)) {
						$lang_value = Localization::instance()->lang($cp_val->getValue());
					} else {
						foreach ($cp_list_values as $cp_list_value) {
							$exp = explode('@', $cp_list_value);
							if (count($exp) == 2 && $exp[0] == $cp_val->getValue()) {
								$lang_value = Localization::instance()->lang($exp[1]);
								if (is_null($lang_value)) {
									$lang_value = $exp[1];
								}
							}
						}
					}
					if ( isset( $lang_value)) {
						$cp_val->setValue($lang_value);
					}
				}
				
				if (($cp->getType() == 'date' || $cp->getType() == 'datetime') && $cp_val instanceof CustomPropertyValue) {

					if (!$raw_data) {
						// reports may define their own date format, otherwise use the user's one
						$format = array_var($options, 'date_format') != '' ? array_var($options, 'date_format') : user_config_option('date_format');
						$format_from = "Y-m-d";
						$cp_date_value = $cp_val->getValue();
						
						if ($cp->getType() == 'datetime') {
							$format .= (user_config_option('time_format_use_24') ? " G:i" : " g:i A");
							$format_from = DATE_MYSQL;
						} else {
							// if is date and has time values -> remove them
							if (($tmp_pos = strpos($cp_date_value, " ")) !== false) {
								$cp_date_value = trim(substr($cp_date_value, 0, $tmp_pos));
							}
						}
						
						try {
							$tmp_date = DateTimeValueLib::dateFromFormatAndString($format_from, $cp_date_value);
						} catch (Exception $e) {
							$tmp_date = null;
						}
						$formatted = "";
						if (!($cp_val->getValue() == "" || str_starts_with($cp_val->getValue(), EMPTY_DATE))) {
							if ($tmp_date instanceof DateTimeValue) $formatted = $tmp_date->format($format);
						}
						$cp_val->setValue($formatted);
					}
				}
				
				if ($cp->getType() == 'address' && $cp_val instanceof CustomPropertyValue) {
					$parts = parse_address_custom_property_value($cp_val->getValue());
					if ($raw_data) {
						// Always define $formatted so the address append below is safe even when the
						// stored value is empty or unparseable ($parts is false). The append happens
						// once in the address branch further down; do not append here as well.
						$formatted = $parts ? array(
							'street' => $parts['street'],
							'city' => $parts['city'],
							'state' => $parts['state'],
							'country' => $parts['country_name'],
							'zip_code' => $parts['zip_code'],
						) : array();
					} else if ($parts) {
						$cp_val->setValue(format_address_custom_property_value($cp_val->getValue(), 'object_listing'));
					}
				}

				if($cp->getType() == 'memo' && $cp_val instanceof CustomPropertyValue){
					if (!$raw_data) {
						$cp_val->setValue(nl2br($cp_val->getValue()));
					}
				}
				
				if ($cp->getType() == 'image' && $cp_val instanceof CustomPropertyValue) {
					// if raw_data=true then return the json value as it is in the db, else render the feng component
					if (!$raw_data) {
						$formatted = render_image_custom_property_value(gen_id(), $cp, $cp_val->getValue(), "list");
						$cp_val->setValue($formatted);
					}
				}
				
				if ($cp->getType() == 'object_link' && $cp_val instanceof CustomPropertyValue) {
					// if raw_data=true then return the json value as it is in the db, else render the feng component
					if (!$raw_data) {
						$formatted = render_object_link_custom_property_value(gen_id(), $cp, $cp_val->getValue(), "list");
						$cp_val->setValue($formatted);
					}
				}

				if ($cp->getType() == 'amount' && $cp_val instanceof CustomPropertyValue) {
					// if raw_data=true then return the json value as it is in the db, else render the feng component
					if (!$raw_data) {
						$currency_id = $cp_val->getCurrencyId();
						$currency = Currencies::instance()->findById($currency_id);
                        if ($currency instanceof Currency) {
							$currency_symbol = $currency->getSymbol();
						} else {
							$currency_symbol = config_option('currency_code');
						}
						
						$formatted = format_money_amount($cp_val->getValue(), $currency_symbol);
					}
				}
				
				if ($raw_data && $cp->getType() == 'address') {
					$val_to_show[] = $formatted;
				} else if ($cp->getType() == 'amount'){
					$val_to_show = $formatted;
				} else if ($cp->getType() == 'object_link'){
					$val_to_show .= $formatted;
				} else {
					$val_to_show .= ($val_to_show == "" ? "" : ", ") . ($cp_val instanceof CustomPropertyValue ? $cp_val->getValue() : "");
				}
			}
		}
		// restore original cp type if it was changed in override_custom_property_value hook
		if (isset($cp->original_cp_type)) {
			$cp->setType($cp->original_cp_type);
			unset($cp->original_cp_type);
		}
		
		return $val_to_show;
	}
	
	function get_member_custom_property_value_for_listing($cp, $member_id, $cp_vals=null, $raw_data=false, $options=array()) {
		if (is_null($cp_vals)) {
			$cp_vals = MemberCustomPropertyValues::getMemberCustomPropertyValues($member_id, $cp->getId());
		}
		$val_to_show = "";
		if ($raw_data && $cp->getType() == 'address') {
			$val_to_show = array();
		}
		
		if ($cp->getType() == 'table') {
				
			$rows = array();
			$cpvs = MemberCustomPropertyValues::getMemberCustomPropertyValues($member_id, $cp->getId());
			foreach ($cpvs as $cpval) {
				$row = array();
				$values = str_replace("\|", "%%_PIPE_%%", $cpval->getValue());
				$exploded = explode("|", $values);
				foreach ($exploded as &$v) {
					$v = str_replace("%%_PIPE_%%", "|", $v);
					$v = escape_character($v);
					if (trim($v) != "") $row[] = $v;
				}
				$rows[] = $row;
			}
		
			if (array_var($options, 'table_html')) {
				tpl_assign('cp', $cp);
				tpl_assign('rows', $rows);
				$formatted = tpl_fetch(get_template_path('table_cp_view', 'custom_properties'));
			} else {
				$formatted = "";
				foreach ($rows as $row) {
					$formatted .= ($formatted == "" ? "" : " - ") . implode(', ', $row);
				}
			}
		
			$val_to_show .= $formatted;
			
		} else if ($cp->getType() == 'image') {
			$formatted = "";
			foreach ($cp_vals as $cp_val) {
				if ($cp_val instanceof MemberCustomPropertyValue) {
					// if raw_data=true then return the json value as it is in the db, else render the feng component
					if (!$raw_data) {
						$formatted .= render_image_custom_property_value(gen_id(), $cp, $cp_val->getValue(), "list");
					}
				}
			}
			$val_to_show .= $formatted;
				
		} else if ($cp->getType() == 'object_link') {
			$formatted = "";
			foreach ($cp_vals as $cp_val) {
				if ($cp_val instanceof MemberCustomPropertyValue) {
					// if raw_data=true then return the json value as it is in the db, else render the feng component
					if (!$raw_data) {
						$formatted .= render_object_link_custom_property_value(gen_id(), $cp, $cp_val->getValue(), "list");
					}
				}
			}
			$val_to_show .= $formatted;
				
		} else {
			
			foreach ($cp_vals as $cp_val) {
				if (in_array($cp->getType(), array('contact', 'user')) && $cp_val instanceof MemberCustomPropertyValue) {
					$cp_contact = Contacts::instance()->findById($cp_val->getValue());
					if ($cp_contact instanceof Contact) {
						$cp_val->setValue($cp_contact->getObjectName());
					} else {
						$cp_val->setValue("");
					}
				}

				if ($cp->getType() == 'boolean' && $cp_val instanceof MemberCustomPropertyValue) {
					$cp_val->setValue(format_boolean_cp_value_for_display($cp_val->getValue()));
				}
				
				if ($cp->getType() == 'list' && $cp_val instanceof MemberCustomPropertyValue) {
					
					$all_values = explode(',', $cp->getValues());
					foreach ($all_values as $value) {
						$text = null;
						if (strpos($value, '@') !== false) {
							$exp = explode('@', $value);
							$value = array_var($exp, 0);
							$text = array_var($exp, 1);
						}
						
						if ($text == null) {
							$text = $cp->getCode() == "" ? $value : lang($value);
						} else {
							$text = $cp->getCode() == "" ? $text : lang($text);
						}
						if ($value == $cp_val->getValue()) {
							$cp_val->setValue($text);
							break;
						}
					}
					
				}
					
				if (($cp->getType() == 'date' || $cp->getType() == 'datetime') && $cp_val instanceof MemberCustomPropertyValue) {

					if (!$raw_data) {
						// reports may define their own date format, otherwise use the user's one
						$format = array_var($options, 'date_format') != '' ? array_var($options, 'date_format') : user_config_option('date_format');
						$format_from = "Y-m-d";
							
						if ($cp->getType() == 'datetime') {
							$format .= (user_config_option('time_format_use_24') ? " G:i" : " g:i A");
							$format_from = DATE_MYSQL;
						}
						
						$tmp_date = DateTimeValueLib::dateFromFormatAndString($format_from, $cp_val->getValue());
						
						if (str_starts_with($cp_val->getValue(), EMPTY_DATE)) {
							$formatted = "";
						} else {
							$formatted = $tmp_date->format($format);
						}
						$cp_val->setValue($formatted);
					}
				}
				
				if ($cp->getType() == 'address' && $cp_val instanceof MemberCustomPropertyValue) {
					$parts = parse_address_custom_property_value($cp_val->getValue());
					if ($parts) {
						if ($raw_data) {
							$formatted = array(
								'street' => $parts['street'],
								'city' => $parts['city'],
								'state' => $parts['state'],
								'country' => $parts['country_name'],
								'zip_code' => $parts['zip_code'],
							);
							if (count($cp_vals) > 1) {
								$val_to_show[] = $formatted;
							} else {
								return $formatted;
							}
						} else {
							$cp_val->setValue(format_address_custom_property_value($cp_val->getValue(), 'one_line'));
						}
					}
				}
				if ($raw_data && $cp->getType() == 'address') {
					$val_to_show[] = $formatted;
				} else {
					$val_to_show .= ($val_to_show == "" ? "" : ", ") . ($cp_val instanceof MemberCustomPropertyValue ? $cp_val->getValue() : "");
				}
			}
			if (gettype($val_to_show) == "string") {
				$val_to_show = html_to_text($val_to_show);
			}
		}
		
		return $val_to_show;
	}
	
	/**
	 * @param $amount The amount to format
	 * @param $guess_thousands_separator if thousands separator option is empty this variable specifies if we have to put some value there before formatting
	 * @return string the formatted amount
	 */
	function clean_formatted_money_amount_for_sql($amount, $guess_thousands_separator = true) {
		
		$decimals_separator = user_config_option('decimals_separator');
		$thousand_separator = user_config_option('thousand_separator');

		// if config option doesn't have value for thousand_separator, then guess it using the value un decimals_separator
		// so we can remove it if the user put it in the amount string
		if (!$thousand_separator && $guess_thousands_separator) {
			$thousand_separator = $decimals_separator == ',' ? '.' : ',';
		}
		
		$amount = str_replace($thousand_separator, '', $amount);
		if ($decimals_separator != '.') {
			$amount = str_replace($decimals_separator, '.', $amount);
		}
		
		return $amount;
	}
	
	
	function format_money_amount($number, $symbol = '$', $decimals = null, $decimals_separator = null, $thousand_separator = null, $excel = false) {
		
		if( gettype($number) == "string"){  
			$number = (float) $number;
		}

		if (is_null($decimals)) {
			$decimals = user_config_option('decimal_digits');
		}
		if (is_null($decimals_separator)) {
			$decimals_separator = user_config_option('decimals_separator');
		}
		if (is_null($thousand_separator)) {
			$thousand_separator = user_config_option('thousand_separator');
		}

		if($excel) {
			$decimal_string = $decimals > 0 ? $decimals_separator : '';
			$decimal_string .= str_repeat('0', $decimals);

            $currency_format = '"' . $symbol . ' "#'.$thousand_separator.'##0'.$decimal_string.'_-';
            return 'FORMAT:::' . $currency_format . ':::' .($number ?? 0);
        }
		
		$sign = "";
		if ($number < 0) {
			$sign = "- ";
		}
		$formatted = $sign . $symbol . " " . number_format(abs($number), $decimals, $decimals_separator, $thousand_separator);

		// escape double quotes for csv export
		$formatted = str_replace('"', '""', $formatted);
		
		return trim($formatted);
	}

	function format_amount($number, $decimals = null) {
		
		if (is_null($decimals)) {
			$decimals = user_config_option('decimal_digits');
		}
		$decimals_separator = user_config_option('decimals_separator');
		$thousand_separator = user_config_option('thousand_separator');
		
		$sign = "";
		if ($number == '') {
			$number = 0;
		}
		if ($number < 0) {
			$sign = "- ";
		}
		$formatted = $sign . number_format(abs((float)$number), $decimals, $decimals_separator, $thousand_separator);

		// escape double quotes for csv export
		$formatted = str_replace('"', '""', $formatted);
		
		return trim($formatted);
	}

	function format_amount_for_excel($number) {
		// Return clean numeric value for Excel calculations
		if ($number == '' || $number === null) {
			return 0;
		}
		return (float) $number;
	}
	
	function format_boolean_to_string($value){
	    switch ( $value ){
	        case 1:
	            $result = "yes";
	            break;
	        case -1:
	            $result = "no";
	            break;
	        case 0:
	            $result = "";
	            break;
	    }
	    return $result;
	}

	function convertPHPToMomentFormat($format){
		$replacements = [
			'd' => 'DD',
			'D' => 'ddd',
			'j' => 'D',
			'l' => 'dddd',
			'N' => 'E',
			'S' => 'o',
			'w' => 'e',
			'z' => 'DDD',
			'W' => 'W',
			'F' => 'MMMM',
			'm' => 'MM',
			'M' => 'MMM',
			'n' => 'M',
			't' => '', // no equivalent
			'L' => '', // no equivalent
			'o' => 'YYYY',
			'Y' => 'YYYY',
			'y' => 'YY',
			'a' => 'a',
			'A' => 'A',
			'B' => '', // no equivalent
			'g' => 'h',
			'G' => 'H',
			'h' => 'hh',
			'H' => 'HH',
			'i' => 'mm',
			's' => 'ss',
			'u' => 'SSS',
			'e' => 'zz', // deprecated since version 1.6.0 of moment.js
			'I' => '', // no equivalent
			'O' => '', // no equivalent
			'P' => '', // no equivalent
			'T' => '', // no equivalent
			'Z' => '', // no equivalent
			'c' => '', // no equivalent
			'r' => '', // no equivalent
			'U' => 'X',
		];
		$moment_format = strtr($format, $replacements);
		return $moment_format;
	}
	/**
	* Format fileType
	*
	* @access public
	* @param string
	* @return string
	*/
  	function file_types_friendly_name($id) {
		if ($id <= 0) {
			return lang('unknown file type');
		}
		$file_type = FileTypes::instance()->findById($id);
		if (is_null($file_type)) {
			return lang('unknown file type');
		}

		$extension = strtolower(trim($file_type->getExtension()));
		$lang_key = 'file type friendly name ' . $extension;

		// Use the translated name if the key exists; otherwise fall back to the
		// value stored in the table or, as a last resort, the extension itself.
		if (Localization::instance()->lang_exists($lang_key)) {
			return lang($lang_key);
		}

		$stored = $file_type->getColumnValue('friendly_name');
		return ($stored !== null && $stored !== '') ? $stored : $extension;
	} // file_types_friendly_name

	function format_percentage_value_for_excel($value, $params = array()) {
		if (is_null($value)) {
			return '';
		}

		if (is_string($value)) {
			$value = (float) $value;
		}

		$decimals = array_var($params, 'decimal_digits', user_config_option('decimal_digits'));
		$decimals_separator = array_var($params, 'decimals_separator', user_config_option('decimals_separator'));

		$decimal_string = $decimals > 0 ? '.' : '';
		$decimal_string .= str_repeat('0', $decimals);

		$percentage_format = '##0'.$decimal_string.'_-'. ' ' . '"%"';

		return 'FORMAT:::' . $percentage_format . ':::' .($value ?? 0);
	}



	/**
	 * Replaces temporary images in HTML with base64 encoded image data.
	 *
	 * @param string $html The HTML content to search for images.
	 * @return string The HTML content with temporary images replaced.
	 */
	function replace_tmp_images_with_content($html) {

		// Find all image tags in the HTML with the src attribute
		$matches = array();
		preg_match_all('/<img[^>]*src="([^"]+)"/', $html, $matches);
		$images = $matches[1];

		// If there are images, loop through each one and replace it with base64 encoded image data
		if (count($images) > 0) {
			foreach ($images as $image) {
				// Check if the image source starts with the temporary image URL
				if (str_starts_with($image, with_slash(ROOT_URL).'tmp/')) {
					// Replace the URL with the ROOT constant to get the actual image path
					$image_path = str_replace(ROOT_URL, ROOT, $image);
					// Read the image content
					$content = file_get_contents($image_path);
					// Replace the image source with base64 encoded image data
					$html = str_replace($image, 'data:image;base64,'.base64_encode($content), $html);
				}
			}
		}

		// Return the modified HTML content
		return $html;
	}
