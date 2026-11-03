<?php

  /**
  * Members
  *
  * @author Diego Castiglioni <diego.castiglioni@fengoffice.com>
  */
  class Members extends BaseMembers {
    
	static function getSubmembers(Member $member, $recursive = true, $extra_conditions="", $order_by=null, $order_dir=null, $offset = -1, $limit = -1) {
		if (is_null($order_by)) $order_by = "name";
		if (is_null($order_dir)) $order_dir = "ASC";
		$order_by_sql = '';
		if (is_array($order_by)) {
			foreach ($order_by as $ob) $order_by_sql .= ($order_by_sql==''?'':',') . "`$ob` $order_dir";
		} else {
			$order_by_sql = "`$order_by` $order_dir";
		}
		
		$params = array(
				'conditions' => '`parent_member_id` = ' . $member->getId() .' '. $extra_conditions,
				'order' => $order_by_sql,
		);
		if ($limit > 0 && $offset >= 0) {
			$params['limit'] = $limit;
			$params['offset'] = $offset;
		}
		
		$members = Members::instance()->findAll($params);
		if ($recursive) {
	  		foreach ($members as $m) {
	  			$members = array_merge($members, self::getSubmembers($m, $recursive));
	  		}
		}
		
		return $members;
	}
	
	static function getByDimensionObjType($dimension_id, $object_type_id) {
		return Members::instance()->findAll(array("conditions" => array("`dimension_id` = ? AND `object_type_id` = ?", $dimension_id, $object_type_id)));
	}
	
	/**
	 * 
	 * Find all members that have $id at 'object_id_column'
	 * Also accepts as optional parameter dimension_id
	 * @return Member
	 */
	static function findByObjectId($id, $dimension_id = null ) {
		$conditions = 	"`object_id` = '$id' ";
		if (!is_null($dimension_id)) {
			$conditions .= " AND dimension_id = '$dimension_id' "; 
		}		
		return self::instance()->findAll(array("conditions" => array($conditions) ));
	}	
	
	/**
	 * 
	 * Find one members that have $id at 'object_id_column'
	 * Also accepts as optional parameter dimension_id
	 * @return Member
	 */
	static function findOneByObjectId($id, $dimension_id = null ) {
		$allMembers = self::findByObjectId($id, $dimension_id);
		if(is_array($allMembers) && count($allMembers)) {
			return $allMembers[0];	
		}
		return null;
	}
	
	static $members_cache = array();
	static function getMemberById($id) {
		$m = array_var(self::$members_cache, $id);
		if (!$m instanceof Member) {
			$m = Members::instance()->findById($id);
			if ($m instanceof Member) {
				self::$members_cache[$id] = $m;
			}
		}
		return $m;
	}

	static function getMembersById($ids) {
		if (!is_array($ids)) $ids = array($ids);
		$members = array();
		foreach ($ids as $id) {
			$members[] = self::getMemberById($id);
		}
		return $members;
	}
	
	
	function canContainObject($object_type_id, $member_type_id, $dimension_id){
		$res = DB::execute("SELECT dimension_id FROM ".TABLE_PREFIX."dimension_object_type_contents WHERE `dimension_id` = ".$dimension_id." AND 
				`dimension_object_type_id` = ".$member_type_id." AND `content_object_type_id` = '$object_type_id'");
		return $res->numRows() > 0;
	}
	

	/**
	 * @abstract Returns all the parents of the member ids passed by parameters, does not check permissions
	 * @param array $members_ids: child member ids to retrieve parents
	 * @param boolean $only_ids: if true then only the parent member ids will be returned, otherwise the member objects will be returned 
	 */
	static function getAllParentsInHierarchy($members_ids, $only_ids = false) {
		$parent_members = array();
		$parent_member_ids = array();
		
		$tmp_parent_member_ids = array_filter($members_ids);
		$queried_member_ids = array();
		while (count($tmp_parent_member_ids) > 0) {
			$to_query = array();
			foreach ($tmp_parent_member_ids as $member_id) {
				$member_id = (int)$member_id;
				if ($member_id > 0 && !isset($queried_member_ids[$member_id])) {
					$queried_member_ids[$member_id] = true;
					$to_query[] = $member_id;
				}
			}
			if (count($to_query) == 0) break;

			$tmp_parent_member_ids = DB::executeAll("SELECT parent_member_id FROM ".TABLE_PREFIX."members WHERE id IN (".implode(',', $to_query).")");
			$tmp_parent_member_ids = array_filter(array_flat($tmp_parent_member_ids));
		
			$parent_member_ids = array_unique(array_merge($parent_member_ids, $tmp_parent_member_ids));
		}
		
		if ($only_ids) {
			return $parent_member_ids;
		} else {
			if (count($parent_member_ids) > 0) {
				$parent_members = Members::instance()->findAll(array('conditions' => 'id IN ('.implode(',', $parent_member_ids).')'));
			}
			return $parent_members;
		}
	}

	/**
	 * Returns id => parent_member_id for the given members and every ancestor.
	 * Used to walk parent chains without one query per member.
	 *
	 * @param array $members_ids
	 * @return array
	 */
	static function getParentMemberIdMap($members_ids) {
		$parent_of = array();
		$tmp = array();
		if (is_array($members_ids)) {
			foreach ($members_ids as $member_id) {
				$member_id = (int)$member_id;
				if ($member_id > 0) $tmp[] = $member_id;
			}
		}
		$queried_member_ids = array();
		while (count($tmp) > 0) {
			$to_query = array();
			foreach ($tmp as $member_id) {
				$member_id = (int)$member_id;
				if ($member_id > 0 && !isset($queried_member_ids[$member_id])) {
					$queried_member_ids[$member_id] = true;
					$to_query[] = $member_id;
				}
			}
			if (count($to_query) == 0) break;

			$rows = DB::executeAll("SELECT id, parent_member_id FROM ".TABLE_PREFIX."members WHERE id IN (".implode(',', $to_query).")");
			$tmp = array();
			if (!is_array($rows)) break;
			foreach ($rows as $row) {
				$id = (int)$row['id'];
				$parent_id = (int)$row['parent_member_id'];
				$parent_of[$id] = $parent_id;
				if ($parent_id > 0 && !isset($queried_member_ids[$parent_id])) {
					$tmp[] = $parent_id;
				}
			}
		}
		return $parent_of;
	}
	

	/**
	 * @abstract Returns all the childs of the member ids passed by parameters, does not check permissions
	 * @param array $members_ids: parent member ids to retrieve childs
	 * @param boolean $only_ids: if true then only the child member ids will be returned, otherwise the member objects will be returned 
	 */
	static function getAllChildrenInHierarchy($members_ids, $only_ids = false) {
		$child_members = array();
		$child_member_ids = array();
		
		$tmp_child_member_ids = array_filter($members_ids);
		while (count($tmp_child_member_ids) > 0) {
		
			$tmp_child_member_ids = DB::executeAll("SELECT id FROM ".TABLE_PREFIX."members WHERE parent_member_id IN (".implode(',', $tmp_child_member_ids).")");
			$tmp_child_member_ids = array_filter(array_flat($tmp_child_member_ids));
		
			$child_member_ids = array_unique(array_merge($child_member_ids, $tmp_child_member_ids));
		}
		
		if ($only_ids) {
			return $child_member_ids;
		} else {
			if (count($child_member_ids) > 0) {
				$child_members = Members::instance()->findAll(array('conditions' => 'id IN ('.implode(',', $child_member_ids).')'));
			}
			return $child_members;
		}
	}
	
	
	static function getTypeNameToShowByObjectType($dimension_id, $object_type_id, $ot_name=null, $is_plural=false) {
		$option_name = 'custom_object_type_name';
		if ($is_plural) {
			$option_name = 'custom_object_type_name_plural';
		}
	   $custom_name = trim(DimensionObjectTypeOptions::getOptionValue($dimension_id, $object_type_id, $option_name));
       
	   if ($custom_name != '' ){
	       return $custom_name;
	   }else{
	       if (is_null($ot_name)){
	           $ot_name = lang( ObjectTypes::instance()->findById($object_type_id)->getName() . ($is_plural ? 's' : ''));
	       }
	       return $ot_name;
	   }	   
	}
	
	static function getCustomMemberNameToShow($dimension_id, $object_type_id, $is_plural=false) {
		
		$option_name = 'custom_object_type_name';
		if ($is_plural) {
			$option_name = 'custom_object_type_name_plural';
		}
	    $custom_name = trim(DimensionObjectTypeOptions::getOptionValue($dimension_id, $object_type_id, $option_name));
	    
	    $custom_value = '';
	    if ($custom_name != '' ){
	        $custom_value = $custom_name;
	    }
	    return $custom_value;
	}
	
	function getDefinition($ot_id, $dimension_id = null) {
	    
	    $result = array();
	    $ot = ObjectTypes::instance()->findById($ot_id);
	    
	    $member_columns = array('id', 'dimension_id', 'object_type_id', 'name', 'parent_member_id');
	    foreach ($member_columns as $c) {
	    	$result[$c]= array( 'id'=>$c, 'type' => $this->getColumnType($c), 'label'=>lang( 'field '.get_class($this).' '.$c ));
	    }
	    
	    if (class_exists($ot->getHandlerClass())) {
	    	
	    	eval('$managerInstance = ' . $ot->getHandlerClass() . "::instance();");
	    	$object_definition = $managerInstance->getDefinition($ot_id);
	    	
	    	foreach ($object_definition as $prop_id => $prop_data) {
	    		if (!isset($result[$prop_id])) {
	    			$result[$prop_id] = $prop_data;
	    		}
	    	}
	    }
	    
	    if (is_null($dimension_id)) {
	    	$dim_ids = DimensionObjectTypes::getDimensionIdsByObjectTypeId($ot_id);
	    	if (count($dim_ids) > 0) $dimension_id = $dim_ids[0];
	    }
	    
	    if (is_numeric($dimension_id) && $dimension_id > 0) {
		    $associations = DimensionMemberAssociations::getAllAssociatationsForObjectType($dimension_id, $ot_id);
		    $dim_reference = Dimensions::instance()->findById($dimension_id);
		    
		    foreach ($associations as $association) { /* @var $association DimensionMemberAssociation */
		    	$key = 'dim_association_'.$association->getId();
		    	$assoc_info = $association->getArrayInfo($dim_reference);
		    	
		    	if (is_array($assoc_info)) {
			    	$result[$key] = array(
		    			'id' => array_var($assoc_info, 'id'),
		    			'name' => array_var($assoc_info, 'name'),
		    			'code' => array_var($assoc_info, 'code'),
		    			'assoc_dimension_id' => array_var($assoc_info, 'assoc_dimension_id'),
		    			'assoc_object_type_id' => array_var($assoc_info, 'assoc_object_type_id'),
		    			'is_reverse' => array_var($assoc_info, 'is_reverse'),
			    	);
		    	}
		    }
	    }
	    
	    Hook::fire("additional_member_definition_columns", $ot_id, $result);
	    
	    return $result;
	}

static function memberHasRelatedObjects(Member $member, $extra_conditions = "") {

    $sql = "
        SELECT DISTINCT(om.object_id) AS object_id
        FROM " . TABLE_PREFIX . "object_members om
        INNER JOIN " . TABLE_PREFIX . "objects o ON om.object_id = o.id
        INNER JOIN " . TABLE_PREFIX . "object_types ot ON o.object_type_id = ot.id
        WHERE om.member_id = " . $member->getId() . "
          AND om.is_optimization = 0
          AND ot.type != 'dimension_object'
          AND NOT (
                ot.type = 'located'
            AND (ot.name = 'report' OR ot.name = 'template')
          )
    ";

    // add extra conditions if any
    if (!empty($extra_conditions)) {
        $sql .= " " . $extra_conditions . " ";
    }

    $rows = DB::executeAll($sql);


    if (empty($rows)) {
        return false;
    }

    $member_object_id = $member->getObjectId();

    foreach ($rows as $row) {
        $object_id = $row['object_id'];

        if ($object_id != $member_object_id) {
            return true;
        }
    }

    return false;
}




  }
