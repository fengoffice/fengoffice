<?php

/**
 * Member controller
 *
 * @version 1.0
 * @author Alvaro Torterola <alvaro.torterola@fengoffice.com>
 */
class MemberController extends ApplicationController {
        
	/**
	 * Prepare this controller
	 *
	 * @param void
	 * @return MemberController
	 */
	function __construct() {
		parent::__construct();
		prepare_company_website_controller($this, 'website');
	}
	
	
	function init() {
		
		$ot = ObjectTypes::instance()->findById(array_var($_REQUEST, 'type_id'));
		$dim = Dimensions::instance()->findById(array_var($_REQUEST, 'dim_id'));
		$group_by_value = 'mem_path';
		if($ot instanceof ObjectType && $dim instanceof Dimension) {
			$ot_id = $ot->getId();
			$dim_id = $dim->getId();
			$config_option_name = 'member_list_group_by_' . $dim_id . '_' . $ot_id;
			$group_by_value = user_config_option($config_option_name, 'mem_path');
		}
		$config = array(
			'object_type_id' => array_var($_REQUEST, 'type_id'),
			'object_subtype_id' => array_var($_REQUEST, 'subtype_id'),
			'dimension_id' => array_var($_REQUEST, 'dim_id'),
			'last_group_field' => $group_by_value,
			'dimension_code' => $dim instanceof Dimension ? $dim->getCode() : '',
			'object_type_name' => $ot instanceof ObjectType ? $ot->getName() : '',
			'object_type_icon_cls' => $ot instanceof ObjectType ? $ot->getIconClass() : '',
		);
		
		require_javascript("og/MemberManager.js");
		ajx_current("panel", "members", null, $config, true);
		ajx_replace(true);
	}
	
	function get_dimension_id() {
		ajx_current("empty");
		$data_to_return = array();
		
		$members_ids = json_decode(array_var($_REQUEST, 'member_id'));
		
		foreach ($members_ids as $key=>$m){
			$member = Members::instance()->findById($m);
			if ($member instanceof Member) {
				$data = array();
				$data['dim_id'] = $member->getDimensionId();
				$data['member_id'] = $member->getId();
				$data_to_return['dim_ids'][] = $data;
			}
		}
		ajx_extra_data(($data_to_return));
	}
	
	
	
	function build_listing_order_parameters($order, $order_dir, $member_type) {
		$order_join_sql = "";
		$financial_columns = array();
		Hook::fire('get_all_member_totals_columns', null, $financial_columns);

		switch ($order){
			/*case 'task_completion_p':
			 $order = "d.task_completion_p";
			 break;
			 case 'time_worked_p':
			 $order = "d.time_worked_p";
			 break;
			 case 'total_tasks':
			 $order = "d.total_tasks";
			 break;
			 case 'completed_tasks':
			 $order = "d.completed_tasks";
			 break;
			 case 'total_estimated_time':
			 $order = "d.total_estimated_time";
			 break;
			 case 'total_worked_time':
			 $order = "d.total_worked_time";
			 break;*/
			case 'name':
			case 'display_name':
				$order = "mem.display_name";
				break;
			case 'description':
				$order = "mem.".$order;
				break;
			case 'days_since_created':
				$order = "o.created_on";
				break;
			case 'mem_path':
				$order_join_sql = "LEFT JOIN ".TABLE_PREFIX."members mem_parent ON mem.parent_member_id = mem_parent.id";
				$order = "mem_parent.`name`";
				break;
			case 'created_on':
				$order = "o.created_on";
				break;
			case 'object_subtype_name':
				$order = "os.name";
				break;
			default:
				// let a plugin resolve a column only it understands (e.g. a state derived from several
				// member columns); it answers array('order' => sql, 'order_join_sql' => sql) or nothing
				$plugin_order = null;
				Hook::fire('member_listing_order_column', array('order' => $order, 'member_type' => $member_type), $plugin_order);
				if (is_array($plugin_order) && array_var($plugin_order, 'order', '') != '') {
					$order = $plugin_order['order'];
					$order_join_sql = array_var($plugin_order, 'order_join_sql', '');
					break;
				}

				// check if order column is a custom property
				if (str_starts_with($order, "cp_")) {
					$cp_id = str_replace("cp_", "", $order);
					// the id comes from the request and goes into the join: digits only, findById() is no check
					// because MySQL casts '5 AND ...' to 5 and finds the row (0 finds nothing => sort by name)
					$cp_id = ctype_digit($cp_id) ? (int) $cp_id : 0;

					if ($member_type->getType() == 'dimension_group') {
						$cp = MemberCustomProperties::instance()->findById($cp_id);
						if ($cp instanceof MemberCustomProperty) {
							$order_join_sql = "LEFT JOIN ".TABLE_PREFIX."member_custom_property_values cpv ON cpv.member_id=mem.id AND cpv.custom_property_id=$cp_id";
							if ($cp->getType() == 'contact' || $cp->getType() == 'user') {
								$order_join_sql .= " LEFT JOIN ".TABLE_PREFIX."objects ocpv ON ocpv.id=cpv.`value`";
								$order = "ocpv.`name`";
							} else {
								if($cp->getType() == 'numeric' || $cp->getType() == 'amount'){
                                    $order = "CAST(cpv.value AS DECIMAL(10,4))";
                                }else{
                                    $order = "cpv.`value`";
                                }
							}
						} else {
							$order = 'mem.`name`';
						}
						
					} else if ($member_type->getType() == 'dimension_object') {
						$cp = CustomProperties::instance()->findById($cp_id);
						if ($cp instanceof CustomProperty) {
							if ($cp->getObjectTypeId() == $member_type->getId()) {
								$order_join_sql = "LEFT JOIN ".TABLE_PREFIX."custom_property_values cpv ON cpv.object_id=mem.object_id AND cpv.custom_property_id=$cp_id";
								if ($cp->getType() == 'contact' || $cp->getType() == 'user') {
									$order_join_sql .= " LEFT JOIN ".TABLE_PREFIX."objects ocpv ON ocpv.id=cpv.`value`";
									$order = "ocpv.`name`";
								} else {
									if($cp->getType() == 'numeric' || $cp->getType() == 'amount'){
										$order = "CAST(cpv.value AS DECIMAL(10,4))";
									}else{
										$order = "cpv.`value`";
									}
								}
							} else {
								// get additional custom properties of the dimension object
								$cp_ids = [];
								$manager_class = $member_type->getHandlerClass();
								$manager = new $manager_class();
								if ($manager instanceof ContentDataObjects) {
									$add_cps = $manager->getAdditionalCustomProperties();
									foreach ($add_cps as $add_cp) {
										$cp_ids[] = $add_cp->getId();
									}
								}
								// only order by $cp_id if it is one of the additional custom properties of the dimension object
								if (in_array($cp_id, $cp_ids)) {
									$order_join_sql .= "";
									$order = "cpval_".$cp_id.".`value`";
								} else {
									$order = 'mem.`name`';
								}
							}

						} else {
							$order = 'mem.`name`';
						}
						
					} else {
						$order = 'mem.`name`';
					}
					
				} else if (str_starts_with($order, "dimassoc_")) {
					// check if order column is an associated dimension
					$assoc_id = str_replace("dimassoc_", "", $order);
					// digits only, like the custom property id above
					$assoc_id = ctype_digit($assoc_id) ? (int) $assoc_id : 0;
					$assoc = DimensionMemberAssociations::instance()->findById($assoc_id);
					if ($assoc instanceof DimensionMemberAssociation) {
						if ($assoc->getObjectTypeId() == $member_type->getId()) {
							$order_join_sql .= "
								LEFT JOIN ".TABLE_PREFIX."member_property_members ord_mpm ON ord_mpm.member_id=mem.id AND ord_mpm.association_id=$assoc_id
								LEFT JOIN ".TABLE_PREFIX."members ord_mem ON ord_mem.id=ord_mpm.property_member_id";
						} else {
							$order_join_sql .= "
								LEFT JOIN ".TABLE_PREFIX."member_property_members ord_mpm ON ord_mpm.property_member_id=mem.id AND ord_mpm.association_id=$assoc_id
								LEFT JOIN ".TABLE_PREFIX."members ord_mem ON ord_mem.id=ord_mpm.member_id";
						}
						$order = "ord_mem.`name`";
					} else {
						$order = 'mem.`name`';
					}
					
				} else if (count($financial_columns) > 0 && in_array($order, $financial_columns)){ 
					$order_join_sql = "
						LEFT JOIN ".TABLE_PREFIX."member_totals memtotals ON memtotals.member_id = mem.id
					";
					$order = "memtotals.".$order;
				} else {
					// check if order column is specific from associated member type table
					
					$table_name = $member_type instanceof ObjectType ? trim($member_type->getTableName()) : '';
					if ($table_name != '' && checkTableExists(TABLE_PREFIX.$table_name) && check_column_exists(TABLE_PREFIX.$table_name, $order)) {
						$order = "obj_type_table." . $order;
					}  else {
						// check if associated obj has the column
						$ord_found = false;
						if ($member_type->getType() == 'dimension_object' && $member_type->getHandlerClass() != '') {
							eval('$member_ot_manager = '.$member_type->getHandlerClass().'::instance();');
							
							$assoc_objs_cols = $member_ot_manager->getAssociatedObjectsFixedColumns();
							$assoc_ot_managers = $member_ot_manager->getAssociatedObjectManagers();
							
							foreach ($assoc_objs_cols as $key_col => $cols) {
								if (!$ord_found) {
									foreach ($cols as $col) {
										if ($col['col'] == $order) {
											$assoc_ot_manager = array_var($assoc_ot_managers, $key_col);
											if ($assoc_ot_manager instanceof ContentDataObjects) {
												$order_join_sql .= "
													LEFT JOIN ".TABLE_PREFIX . $member_type->getTableName()." mem_obj ON mem_obj.object_id=mem.object_id
													LEFT JOIN ".$assoc_ot_manager->getTableName()." assoc_obj ON assoc_obj.object_id=mem_obj.$key_col
												";
												$order = "assoc_obj.$order";
												$ord_found = true;
											}
											break;
										}
									}
								}
							}
						}
						
						// no allowed order => set order as name
						if (!$ord_found) {
							$order = 'mem.`name`';
						}
					}
				}
				break;
		}
		// ASC or DESC only: the direction comes from the request and goes into the ORDER BY
		$order_dir = strtoupper(trim((string) $order_dir)) == 'DESC' ? 'DESC' : 'ASC';
		
		return array('order' => $order, 'order_dir' => $order_dir, 'order_join_sql' => $order_join_sql);
	}
	
    /**
     * @param $dimension
     * @param $member_type_id
     * @param string $mem_table_prefix
     * @param array $filter_members_id
     * Structure [id_dimension_member_associations => value]
     * Example [23 => 1044]
     * @return array
     */
	function build_listing_associated_dimensions_parameters($dimension, $member_type_id, $mem_table_prefix='mem',$filter_members_id=[]) {
		if (!$member_type_id) return array();
		if (!$dimension instanceof Dimension) return array();
		
		$persons_dim = Dimensions::findByCode('feng_persons');
		if ($persons_dim instanceof Dimension) $persons_dim_id = $persons_dim->getId();
		else $persons_dim_id = 0;
		
		// get associations (exclude persons dimension)
		$associated_dimension_ids = array();
		$dimension_associations = DimensionMemberAssociations::instance()->findAll(array(
				"conditions" => array("(`dimension_id` = ? AND `associated_dimension_id` != ? AND `object_type_id` = ?)
						OR (`associated_dimension_id` = ? AND `dimension_id` != ? AND `associated_object_type_id` = ?)",
						$dimension->getId(), $persons_dim_id, $member_type_id, $dimension->getId(), $persons_dim_id, $member_type_id)
		));
		
		// dimension ids
		$enabled_dimensions = config_option("enabled_dimensions");
		foreach ($dimension_associations as $da) {
			/* @var $da DimensionMemberAssociation */
			if ($da->getDimensionId() == $dimension->getId() && in_array($da->getAssociatedDimensionMemberAssociationId(), $enabled_dimensions)) {
				$associated_dimension_ids[] = $da->getAssociatedDimensionMemberAssociationId();
			} else if (in_array($da->getDimensionId(), $enabled_dimensions)) {
				$associated_dimension_ids[] = $da->getDimensionId();
			}
		}
		
		// get current selected members that area associated to this dimension
		$associated_member_ids = array();
		$context = active_context();
		if (is_array($context)) {
			foreach ($context as $sel) {
				if ($sel instanceof Member && $dimension->getId() != $sel->getDimensionId() && in_array($sel->getDimensionId(), $associated_dimension_ids)) {
					$associated_member_ids[] = $sel->getId();
				}
			}
		}
		
		// build associated member conditions
		$member_association_cond = "";
		foreach ($associated_member_ids as $amid) {
			if (is_numeric($amid) && $amid > 0) {
				// include associated member's children in the conditions
				$assoc_mem_ids = array($amid);
				
				$child_mem_ids = Members::instance()->getAllChildrenInHierarchy(array($amid), true);
				if (count($child_mem_ids) > 0) {
					$assoc_mem_ids = array_merge($assoc_mem_ids, $child_mem_ids);
				}
				
				$mem_ids_str = "(".implode(',', $assoc_mem_ids).")";
				
				$member_association_cond .= "
					AND EXISTS (SELECT `mpm`.id FROM ".TABLE_PREFIX."member_property_members `mpm` WHERE `mpm`.member_id = $mem_table_prefix.id AND `mpm`.property_member_id IN $mem_ids_str )
				";
			}
		}
		
		// joins to retrieve dimension association columns
		$only_first_row_of_joins = array();
		$dimension_association_joins = array();
		$dimension_association_sel_cols = "";
		$group_by = "";
		$da = 0;
		foreach ($dimension_associations as $dassoc) {
			$da = $dassoc->getId();
			/* @var $da DimensionMemberAssociation */
			$thecol = $dassoc->getDimensionId() == $dimension->getId() ? "member_id" : "property_member_id";
			$thecol_assoc = $dassoc->getDimensionId() == $dimension->getId() ? "property_member_id" : "member_id";
			
			$join_str = "LEFT JOIN ".TABLE_PREFIX."member_property_members mem_pm".$da." ON mem_pm".$da.".$thecol=$mem_table_prefix.id AND mem_pm".$da.".association_id=".$dassoc->getId()."
			";
			$dimension_association_sel_cols .= ", GROUP_CONCAT(DISTINCT COALESCE(mem_pm".$da.".$thecol_assoc, '0')) AS dimassoc_".$dassoc->getId();
			
			$dimension_association_joins[] = $join_str;
			
			$first_row_cond = " AND IF (mem_pm".$da.".id>0, mem_pm".$da.".id=(SELECT pu.id FROM ".TABLE_PREFIX."member_property_members pu WHERE pu.association_id=$da AND pu.$thecol=$mem_table_prefix.id LIMIT 1), true) ";
			$only_first_row_of_joins[] = $first_row_cond;
		}
		$dimension_association_joins_sql = "";
		if (count($dimension_association_joins)) {
			$dimension_association_joins_sql = implode(" ", $dimension_association_joins);
			$group_by = "GROUP BY $mem_table_prefix.id";
		}
		if(!empty($filter_members_id) and is_array($filter_members_id)){
		    foreach($filter_members_id as $key=>$value){
                // association id => member id: both go into the query
                $member_association_cond.=" AND mem_pm".(int)$key.".property_member_id  = ".(int)$value." ";
            }
        }
		
		return array(
			'assocs' => $dimension_associations, 'dims' => $associated_dimension_ids, 
			'assoc_members' => $associated_member_ids, 'member_assoc_cond' => $member_association_cond,
			'assoc_joins_sql' => $dimension_association_joins_sql, 'assoc_joins_cols' => $dimension_association_sel_cols, 'group_by' => $group_by,	
			'only_first_row_of_joins' => $only_first_row_of_joins,
		);
	}
	
	function build_listing_parent_condition($dimension, $parent_id) {
        $parent=array();
		if(is_array($parent_id)){
            foreach($parent_id as $member_id){
                $parent[]=Members::instance()->findById($member_id);
            }
        }else {
            $member=null;
		if ($parent_id > 0) {
                $member = Members::instance()->findById($parent_id);
		} else {
			$context = active_context();
			if (is_array($context)) {
			  foreach ($context as $sel) {
				if ($sel instanceof Member && $sel->getDimensionId() == $dimension->getId()) {
                            $member = $sel;
					break;
				}
			  }
			}
		}
            if($member){
                $parent=array($member);
            }
            
        }
		
		if(count($parent)>0){
		$all_parent_ids = array();
            foreach($parent as $member){
                if ($member instanceof Member) {
                    $all_parent_ids = array_merge($all_parent_ids,$member->getAllChildrenIds(false));
                    $all_parent_ids[] = $member->getId();
                }
		}
		
            return count($all_parent_ids)>0 ? "AND mem.parent_member_id IN (".implode(',',$all_parent_ids).")" : "";
        }
		return "";
	}
	
	/**
	 * Adds a join and a condition for each custom property filter of an internal caller.
	 *
	 * Each filter is array('id' => custom property id, 'condition' => comparison operator, 'value' => value):
	 * the id is read as a number, the operator must be one of the comparisons below and the value is
	 * compared as a number by <, >, <= and >= when it is numeric and as a quoted value otherwise, so a
	 * filter built from user input cannot add SQL.
	 *
	 * @param array $cp_filters
	 * @param string $SQL_EXTRA_JOINS
	 * @param string $extra_conditions
	 * @throws InvalidArgumentException if an operator is not a comparison
	 */
	function setCPConditions($cp_filters, &$SQL_EXTRA_JOINS, &$extra_conditions){
	    $operators = array('=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE');
	    foreach(array_values($cp_filters) as $i => $cp_condition){
	        $cp_id = (int) array_var($cp_condition, 'id');
	        // one alias per filter, not per property: two filters on one property (a range) would repeat it
	        $alias = "cpv".$cp_id."_".$i;
	        $operator = strtoupper(trim((string) array_var($cp_condition, 'condition')));
	        if (!in_array($operator, $operators, true)) {
	            throw new InvalidArgumentException("Invalid custom property filter operator: $operator");
	        }
	        $SQL_EXTRA_JOINS .= " INNER JOIN ".TABLE_PREFIX."custom_property_values ".$alias." ON mem.object_id = ".$alias.".object_id";

	        $extra_conditions.= " AND ".$alias.".custom_property_id=".$cp_id;
	        // an ordering comparison keeps a number unquoted, so numeric properties order as numbers ('9' > '10'
	        // as text); =, != and LIKE stay text matches, since as numbers 'abc' = 0 would be true. Anything
	        // else, or a number a float cannot hold (it would print as INF), is a quoted value
	        $value = array_var($cp_condition, 'value');
	        $orders = in_array($operator, array('<', '>', '<=', '>='), true);
	        $sql_value = $orders && is_numeric($value) && is_finite($value + 0) ? $value + 0 : DB::escape((string) $value);
	        $extra_conditions.= " AND ".$alias.".value ".$operator." ".$sql_value;
	    }
	}
	
	/**
	 * The listing parameters of a request (c=member&a=listing, and advanced_core's listing_grouped): the
	 * request without the keys that carry SQL fragments or that are put into the query as they come.
	 * Those are for internal PHP callers only (reports, the API, WebDAV...); from a request they would
	 * let any logged-in user run SQL. The list UI never sends them.
	 *
	 * @param array $request
	 * @return array
	 */
	static function listing_request_parameters($request) {
		$internal_only = array('extra_conditions', 'extra_join_conditions', 'cp_filters', 'filter_members_id',
			'sub_type_object', 'join_with_searchable_objects', 'search_string', 'only_allowed_properties');
		foreach ($internal_only as $key) {
			unset($request[$key]);
		}
		return $request;
	}

	function listing($parameters = null) { 
		$return_the_list = true;
		// if parameters not specified => use the request, without the parameters for internal callers
		if (is_null($parameters)) {
			ajx_current("empty");
			$parameters = self::listing_request_parameters($_REQUEST);
			$return_the_list = false;
		}
		
		// get all variables from parameters array
		$start = array_var($parameters,'start', '0');
		$limit = array_var($parameters,'limit', user_config_option('members_per_page', config_option('files_per_page')));
		$order = array_var($parameters,'sort');
		$order_dir = array_var($parameters,'dir');
		// ids only: findById() still finds the row for '5 OR 1=1' (MySQL casts it to 5), and the type id
		// reaches SQL as it comes (list totals, listing hooks)
		$dimension_id = (int) array_var($parameters, 'dim_id');
		$member_type_id = (int) array_var($parameters, 'type_id');
		$parent_id = array_var($parameters, 'parent_id');
		$filter_members_id = array_var($parameters,"filter_members_id");
		$archived = array_var($parameters,"archived");
		
        //this is to bring just the first levels of sonf of the defined parent_id in the otherside just will bring all the element with unde the parent_id
        $just_parent_sons = array_var($parameters, 'just_parent_sons',false);
        //--
		$extra_conditions = array_var($parameters, 'extra_conditions');
        $SQL_EXTRA_JOINS = array_var($parameters, 'extra_join_conditions');
		$use_definition = array_var($parameters, 'use_definition');
		$raw_rows = array_var($parameters, 'raw_rows', false);
		$cp_filters = array_var($parameters, 'cp_filters');
        $sub_type_object = array_var($parameters, 'sub_type_object');
        $exclude_associations_data = array_var($parameters, 'exclude_associations_data');
        // Keep the EXISTS filter for context filtering but skip GROUP_CONCAT JOINs and GROUP BY.
        // Caller is responsible for fetching association column data via a separate batch query.
        $exclude_association_columns = array_var($parameters, 'exclude_association_columns', false);

        // text search filter parameters
        $join_with_searchable_objects = array_var($parameters, 'join_with_searchable_objects');
        $search_string = array_var($parameters, 'search_string');
        $only_allowed_properties = array_var($parameters, 'only_allowed_properties');
        // --

		if ( isset($cp_filters) ){
		    $this->setCPConditions($cp_filters, $SQL_EXTRA_JOINS, $extra_conditions);
		}
		
		if (!is_numeric($start)) $start = 0;
		// a whole number from 0: is_numeric() also takes '0.5' and '-1', which break the LIMIT
		$start = max(0, (int) $start);
		if (!is_numeric($limit)) $limit = user_config_option('members_per_page', config_option('files_per_page'));
		$limit = (int) $limit;
		// Cap only the UI / HTTP request path. Internal callers (WebDAV, API, etc.) may pass higher limits.
		if (!$return_the_list) {
			$limit = max(1, min(MEMBERS_PER_PAGE_MAX, $limit));
		}
		
		// find current dimension
		$dimension = Dimensions::instance()->findById($dimension_id);

		// find member type
		$member_type = ObjectTypes::instance()->findById($member_type_id);

		// dimension associations params
		$assoc_params = array();
		if (!$exclude_associations_data) {
			$assoc_params = $this->build_listing_associated_dimensions_parameters($dimension, $member_type_id,'mem',$filter_members_id);
		}
		$member_association_cond = array_var($assoc_params, 'member_assoc_cond');

		// join params to retrieve dimension association columns (skipped when exclude_association_columns=true)
		$dimension_association_joins_sql = $exclude_association_columns ? '' : array_var($assoc_params, 'assoc_joins_sql');
		$dimension_association_sel_cols  = $exclude_association_columns ? '' : array_var($assoc_params, 'assoc_joins_cols');
		$group_by                        = $exclude_association_columns ? '' : array_var($assoc_params, 'group_by');


		// parent member conditions
        if ($just_parent_sons == false) {
            $parent_member_cond = $this->build_listing_parent_condition($dimension, $parent_id);
        } else {
            if (!is_null($parent_id)) {
                // member ids only: the parent comes from the request too
                $parent_ids = array_map('intval', is_array($parent_id) ? $parent_id : array($parent_id));
                $parent_member_cond = "AND mem.parent_member_id IN (".implode(",", $parent_ids).")";
            }
        }

        
		// member type additional attributes join
		$object_type_join_sql = "";
		$object_type_cols_sql = "";
        $object_subtype_cond = "";
		if ($member_type instanceof ObjectType) {
			$table_name = trim($member_type->getTableName());
			if ($table_name != '' && checkTableExists(TABLE_PREFIX.$table_name)) {
				$object_type_join_sql = "INNER JOIN ".TABLE_PREFIX."$table_name obj_type_table ON obj_type_table.object_id=mem.object_id";
				$object_type_cols_sql = ", obj_type_table.*";
			}

			if ($member_type->getType() == 'dimension_object') {
				$object_type_join_sql .= "
					INNER JOIN ".TABLE_PREFIX."objects o ON o.id=mem.object_id";
			}

			$add_joins = array();
			Hook::fire("member_listing_additional_joins", array('ot' => $member_type), $add_joins);
			foreach ($add_joins as $j) {
				$object_type_join_sql .= " " . $j['join'];
				$object_type_cols_sql .= ", " . $j['cols'];
			}

            if (Plugins::instance()->isActivePlugin('object_subtypes')
                && $member_type->getType() == 'dimension_object'
                && !is_null($sub_type_object) && !empty($sub_type_object)) {
                $object_type_join_sql .= " INNER JOIN ".TABLE_PREFIX."object_subtypes ob_sub_t on ob_sub_t.id=o.object_subtype_id";
                $object_subtype_cond = " AND ob_sub_t.name like " . DB::escape($sub_type_object) . " ";
            }
		}		
		
		// get order params
		$order_params = $this->build_listing_order_parameters($order, $order_dir, $member_type);
		$order = array_var($order_params, 'order');
		$order_dir = array_var($order_params, 'order_dir');
		$order_join_sql = array_var($order_params, 'order_join_sql');
		
		// build member permissions permission conditions
		$pg_array = logged_user()->getPermissionGroupIds();
		if (logged_user()->isAdministrator() || !$dimension->getDefinesPermissions()) {
			$permission_conditions = "";
		} else {
			$permission_conditions = ContactMemberPermissions::sqlMemberHasVisibleAccess('mem.id', implode(',', $pg_array));
		}

		$searchable_objects_cond = "";
		$searchable_objects_join_sql = "";
		if ($member_type->getType() == 'dimension_object' && $join_with_searchable_objects) {

			$searchable_objects_join_sql = "INNER JOIN ".TABLE_PREFIX."searchable_objects so ON so.rel_object_id=mem.object_id";
			if (strpos($search_string, '&') !== false) {
				$searchable_objects_cond = "AND so.content like " . DB::escape('%'.$search_string.'%');
			} else {
				$searchable_objects_cond = "AND MATCH (so.content) AGAINST (" . DB::escape('"' . $search_string . '"') . " IN BOOLEAN MODE)";
			}

			if ($only_allowed_properties) {
				$allowed_property_rows = DB::executeAll("SELECT property FROM ".TABLE_PREFIX."api_searchable_properties
						WHERE object_type_id='".$member_type->getId()."'");
				$allowed_properties = array_flat(array_filter($allowed_property_rows));
				if (count($allowed_properties) > 0) {
					$searchable_objects_cond .= "AND column_name IN ('".implode("','", $allowed_properties)."')";
				} else {
					$searchable_objects_cond .= "AND FALSE";
				}
			}
		}


		// select columns sql part
		$columns_sql = "SELECT mem.*, mem.id as member_id $object_type_cols_sql $dimension_association_sel_cols";
		
		// from table sql part 
		$from_sql = "FROM ".TABLE_PREFIX."members mem";
		
		// joins sql part
		$joins_sql = "
			$order_join_sql
			$object_type_join_sql
			$dimension_association_joins_sql
			$searchable_objects_join_sql
		";

		//extra joins
        $joins_sql .= $SQL_EXTRA_JOINS;

		$archived_cond = ($archived ? "AND mem.archived_by_id>0" : "AND mem.archived_by_id=0");

		// sql conditions part
		$all_conditions_sql = "
				mem.dimension_id=".$dimension->getId()." $archived_cond
				$permission_conditions
				$member_association_cond
				$parent_member_cond
				$extra_conditions
				$object_subtype_cond
				$searchable_objects_cond
		";
		
		// main sql query part
		$main_sql = "
			$from_sql
			$joins_sql
			WHERE
				$all_conditions_sql
		";
		
		// final sql query
		$data_sql = "
				$columns_sql
				$main_sql
				$group_by
				ORDER BY $order $order_dir
				LIMIT $start, $limit
		";

		// execute query
		$rows = DB::executeAll($data_sql);
		if (!is_array($rows)) $rows = array();

		// skip count query and prepareObject when caller only needs raw rows
		if ($raw_rows) {
			return $rows;
		}

		// count results sql
		$total_count_sql = "
				SELECT count(distinct(mem.id)) as total_count
				$main_sql
		";

		// execute count query
		$count_row = DB::executeOne($total_count_sql);
		$total_count = array_var($count_row, 'total_count');
		if ($use_definition) {
			$object = $this->prepareObjectUsingDefinition($rows, $start, $limit, $dimension, $member_type_id, $total_count);
		} else {
			$object = $this->prepareObject($rows, $start, $limit, $dimension, $member_type_id, $total_count);
		}
		// additional data over result
		$params = array('type_id' => $member_type_id, 'from_sql' => $from_sql, 'joins_sql' => $joins_sql, 'conditions_sql' => $all_conditions_sql,
				'group_by' => $group_by, 'order' => $order, 'order_dir' => $order_dir, 'start' => $start, 'limit' => $limit);
		Hook::fire('member_listing_additional_data', $params, $object);

		// return the data or send it to the view
		if ($return_the_list) {
			return $object;
		} else {
			ajx_extra_data($object);
			tpl_assign("listing", $object);
		}
		
	}
	
	
	
	
	function prepareObjectUsingDefinition($rows, $start, $limit, $dimension, $member_type_id, $total, $groups_info=null) {
		$ot = ObjectTypes::instance()->findById($member_type_id);
		
		$object = array(
				"totalCount" => $total,
				"start" => $start,
				"dimension_id" => $dimension->getId(),
				"object_type_id" => $member_type_id,
				"dimension_name" => $dimension->getName(),
				"object_type_name" => $ot instanceof ObjectType ? $ot->getName() : $dimension->getName(),
				"members" => array(),
		);
		
		foreach ($rows as $info) {
			$m = Members::instance()->findById(array_var($info, 'member_id'));
			if ($m instanceof Member) {
				$object["members"][] = $m->getObjectData();
			}
		}
		
		return $object;
	}
	
	
	
	
	
	
	
	function prepareObject($rows, $start, $limit, $dimension, $member_type_id, $total, $groups_info=null) {
		
		$ot = ObjectTypes::instance()->findById($member_type_id);
		$tz_offset = logged_user()->getTimezone();
		
		$object = array(
			"totalCount" => $total,
			"start" => $start,
			"dimension_id" => $dimension->getId(),
			"object_type_id" => $member_type_id,
			"dimension_name" => $dimension->getName(),
			"object_type_name" => $ot instanceof ObjectType ? $ot->getName() : $dimension->getName(),
			"members" => array(),
		);
		if (is_array($groups_info)) {
			$object['groups_info'] = $groups_info;
		}
		$member_ids = array();
		$ids = array();
		for ($i = 0; $i < $limit; $i++){
			if (isset($rows[$i])){
				$info = $rows[$i];
				if (!isset($info['icon_cls'])) {
					$info['icon_cls'] = $ot instanceof ObjectType ? $ot->getIconClass() : "";
				}
				
				$path_ids = array();
				$m = Members::instance()->findById(array_var($info, 'member_id'));
				if (!$m instanceof Member) {
					continue;
				}
				$all_parents = $m->getAllParentMembersInHierarchy();
				foreach ($all_parents as $parent) {
					if (!isset($path_ids[$dimension->getId()])) $path_ids[$dimension->getId()] = array();
					if (!isset($path_ids[$dimension->getId()][$parent->getObjectTypeId()])) $path_ids[$dimension->getId()][$parent->getObjectTypeId()] = array();
					$path_ids[$dimension->getId()][$parent->getObjectTypeId()][] = $parent->getId();
					break;
				}
				$info['mem_path'] = json_encode($path_ids);

				$info['ot_id'] = $m->getObjectTypeId();
				$info['type'] = $m->getTypeNameToShow();
				$info['name'] = $m->getDisplayName();

				$dateArchived = $m->getArchivedOn() instanceof DateTimeValue ? ($m->getArchivedOn()->isToday() ? format_time($m->getArchivedOn(), null, $tz_offset) : format_datetime($m->getArchivedOn(), null, $tz_offset)) : lang('n/a');
				$archived_by = Contacts::instance()->findById($m->getArchivedById());
				$info['archivedBy'] = $archived_by instanceof Contact ? $archived_by->getObjectName() : lang('n/a');
				$info['archivedById'] = $m->getArchivedById();
				$info['dateArchived'] = $dateArchived;
				
				// calculated info
			/*	$more_info = array(
					'total_tasks' => array_var($info, 'total_tasks'),
					'completed_tasks' => array_var($info, 'completed_tasks'),
					'task_completion_p' => number_format(array_var($info, 'task_completion_p'), 2),
					'total_estimated_time' => array_var($info, 'total_estimated_time'),
					'total_worked_time' => array_var($info, 'total_worked_time'),
					'time_worked_p' => number_format(array_var($info, 'time_worked_p'), 2),
				);
				$info = array_merge($info, $more_info);*/
				
				$object["members"][] = $info;
				$member_ids[] = array_var($info, 'member_id');
			}
		}
		
		foreach ($member_ids as $k => &$mid) {
			if (!is_numeric($mid) || $mid==0) unset($member_ids[$k]);
		}
		
		Hook::fire('after_member_prepare_object', array('member_ids' => $member_ids, 'member_type_id' => $member_type_id, 'field' => 'members'), $object);
	
		return $object;
	}
	
	
	function get_parent_permissions() {
		ajx_current("empty");
		
		$dim_id = array_var($_REQUEST, 'dim_id');
		$parent = array_var($_REQUEST, 'parent');
		
		$permission_parameters = array();
		$permission_parameters = get_default_member_permission($parent, $permission_parameters);
		
		$pg_data = array();
		$perms = array();
		foreach ($permission_parameters['member_permissions'] as $pg_id => $p) {
			if (is_array($p) && count($p) > 0) {
				$perms[$pg_id] = $p;
				// type picture_url name is_guest company_name role
				$pg = PermissionGroups::instance()->findById($pg_id);
				if ($pg->getType() == 'permission_groups') {
					$c = Contacts::instance()->findById($pg->getContactId());
					$name = $name = escape_character($c->getObjectName());
					$picture_url = $c->getPictureUrl();
					$company_name = ($c->getCompany() instanceof Contact ? escape_character($c->getCompany()->getObjectName()) : "");
					$type = 'contact';
					$is_guest = $c->isGuest() ? "1" : "0";
					$role = $c->getUserTypeName();
				} else {
					$name = escape_character($pg->getName());
					$picture_url = "";
					$company_name = "";
					$type = 'group';
					$is_guest = "0";
					$role = "";
				}
				
				$pg_data[$pg_id] = array('pg_id' => $pg_id, 'type' => $type, 'picture_url' => $picture_url, 'name' => $name, 'is_guest' => $is_guest, 'company_name' => $company_name, 'role' => $role);
			}
		}
		
		ajx_extra_data(array('perms' => $perms, 'pg_data' => $pg_data));
		
	} 
	
	

	
	/**
	 * Adds a member to a dimension
	 */
	function add() {

		
		if (!can_manage_dimension_members(logged_user())) {
			flash_error(lang('no access permissions'));
			ajx_current("empty");
			return;
		}
		
		$member_data = array_var($_POST, 'member');
		$member = new Member();
		
		if (!is_array($member_data)) {
			
			// check if exists a specific controller that handles this member edition (e.g.: customers)
			$overriden_edit_url = $this->get_overriden_url($member, 'add', array_var($_GET, 'dim_id'), array_var($_GET, 'type'), array_var($_GET, 'parent'));
			if (!is_null($overriden_edit_url)) {
				redirect_to($overriden_edit_url);
			}
			
			$member_data = array();
			if ($name = array_var($_GET,'name') ) {
				$member_data['name'] = $name;
			}
			if ($parent = array_var($_GET,'parent')) {
				tpl_assign('parent_sel', $parent); 
			}
			tpl_assign('member_data', $member_data);
			
			$ret = array();
			Hook::fire('check_additional_member_permissions', array('action' => 'add', 'parent_member_id' => $parent, 'pg_ids' => logged_user()->getPermissionGroupIds()), $ret);
			if (count($ret) > 0 && !array_var($ret, 'ok')) {
				flash_error(array_var($ret, 'message'));
				ajx_current("empty");
				return;
			}
			
			// Permissions
			$permission_parameters = permission_member_form_parameters();
			
			$logged_user_pg = array();
			foreach ($permission_parameters['allowed_object_types'] as $ot){
				$logged_user_pg[] = array(
					'o' => $ot->getId(),
					'w' => 1,
					'd' => can_manage_dimension_members(logged_user()) ? 1 : 0,
					'r' => 1
				);
			}
			$permission_parameters['member_permissions'][logged_user()->getPermissionGroupId()] = $logged_user_pg;
			
			$permission_parameters = get_default_member_permission($parent,$permission_parameters);
			
			tpl_assign('permission_parameters', $permission_parameters);
			//--
			
			$sel_dim = get_id("dim_id");
			$current_dimension = Dimensions::getDimensionById($sel_dim);
			if (!$current_dimension instanceof Dimension) {
				flash_error("dimension dnx");
				ajx_current("empty");
				return;
			}
			$member->setDimensionId($current_dimension->getId());
			$member->setObjectTypeId(array_var($_GET, 'type'));
			
			tpl_assign("member", $member);
			tpl_assign("current_dimension", $current_dimension);
			
			$ot_ids = implode(",", DimensionObjectTypes::getObjectTypeIdsByDimension($current_dimension->getId()));
			$dimension_obj_types = ObjectTypes::instance()->findAll(array("conditions" => "`id` IN ($ot_ids)"));
			$dimension_obj_types_info = array();
			foreach ($dimension_obj_types as $ot) {
				$info = $ot->getArrayInfo(array('id', 'name', 'type'));
				$info['name'] = lang(array_var($info, 'name'));
				$dimension_obj_types_info[] = $info;
			}
			tpl_assign('dimension_obj_types', $dimension_obj_types_info);
			if (isset($_GET['type'])) {
				tpl_assign('obj_type_sel', $_GET['type']);
			} else {
				if (count($dimension_obj_types_info) == 1) {
					tpl_assign('obj_type_sel', $dimension_obj_types_info[0]['id']);
				}
			}
			
			tpl_assign('parents', array());
			tpl_assign('can_change_type', true);
			
			
			$restricted_dim_defs = DimensionMemberRestrictionDefinitions::instance()->findAll(array("conditions" => array("`dimension_id` = ?", $sel_dim)));
			$ot_with_restrictions = array();
			foreach($restricted_dim_defs as $rdef) {
				if (!isset($ot_with_restrictions[$rdef->getObjectTypeId()])) $ot_with_restrictions[$rdef->getObjectTypeId()] = true;
			}
			tpl_assign('ot_with_restrictions', $ot_with_restrictions);
			
			$associations = DimensionMemberAssociations::instance()->findAll(array("conditions" => array("`dimension_id` = ?", $sel_dim)));
			$ot_with_associations = array();
			foreach($associations as $assoc) {
				if (!isset($ot_with_associations[$assoc->getObjectTypeId()])) $ot_with_associations[$assoc->getObjectTypeId()] = true;
			}
			tpl_assign('ot_with_associations', $ot_with_associations);
			
			if (array_var($_GET, 'rest_genid') != "") tpl_assign('rest_genid', array_var($_GET, 'rest_genid'));
			if (array_var($_GET, 'prop_genid') != "") tpl_assign('prop_genid', array_var($_GET, 'prop_genid'));
			
			Hook::fire('before_add_member', array('member'=>$member, 'parent'=>$parent), $ret);
			
		} else {
		try {
			$ok = $this->saveMember($member_data, $member);
			
			if (config_option('add_default_permissions_for_users') && array_var($_GET, 'quick')) {
				if ($member->getParentMemberId() == 0) {
					// if added from quick-add add default permissions for executives, managers and administrators
					$user_types = implode(',', config_option('give_member_permissions_to_new_users'));
					if (trim($user_types) != "") {
						$users = Contacts::instance()->findAll(array('conditions' => "user_type IN (".$user_types.")"));
			
						if (!array_var($_REQUEST, 'permissions')) $_REQUEST['permissions'] = "[]";
						$permissions_decoded = json_decode(array_var($_REQUEST, 'permissions'));
						foreach ($users as $user) {
							$role_perms = RoleObjectTypePermissions::instance()->findAll(array('conditions' => array("role_id=?", $user->getUserType())));
							foreach ($role_perms as $role_perm) {
								$pg_obj = new stdClass();
								$pg_obj->pg = $user->getPermissionGroupId();
								$pg_obj->o = $role_perm->getObjectTypeId();
								$pg_obj->d = $role_perm->getCanDelete();
								$pg_obj->w = $role_perm->getCanWrite();
								$pg_obj->r = 1;
								$permissions_decoded[] = $pg_obj;
							}
						}
						$_REQUEST['permissions'] = json_encode($permissions_decoded);
					}
				} else {
					// inherit permissions from parent member
					if ($member->getParentMemberId() > 0) {
						$perm_params = get_default_member_permission($member->getParentMemberId(), array());
						if (is_array($perm_params) && is_array(array_var($perm_params, 'member_permissions'))) {
							$mem_perms = array_var($perm_params, 'member_permissions');
							$permissions_decoded = array();
							foreach ($mem_perms as $pg_id => $perms) {
								foreach ($perms as $perm) {
									$pg_obj = new stdClass();
									$pg_obj->pg = $pg_id;
									$pg_obj->o = array_var($perm, 'o');
									$pg_obj->d = array_var($perm, 'd');
									$pg_obj->w = array_var($perm, 'w');
									$pg_obj->r = array_var($perm, 'r');
									$permissions_decoded[] = $pg_obj;
								}
							}
							$_REQUEST['permissions'] = json_encode($permissions_decoded);
						}
					}
				}
			}
			
			Env::useHelper('permissions');
			save_member_permissions_background(logged_user(), $member, array_var($_REQUEST, 'permissions'));
			
			if ($ok) {
				ApplicationLogs::createLog($member, ApplicationLogs::ACTION_ADD);
				ajx_extra_data( array(
					"member"=>array(
						"id" => $member->getId(),
						"dimension_id" => $member->getDimensionId()
					)
				));
				$ret = null;
				Hook::fire('after_add_member', $member, $ret);
				
				$select_node = intval(DimensionObjectTypeOptions::getOptionValue($member->getDimensionId(), $member->getObjectTypeId(), 'select_after_creation'));
				if ($select_node) {
					evt_add("external dimension member click", array('dim_id' => $member->getDimensionId(),'member_id' => $member->getId()));
				} else {
					evt_add("update dimension tree node", array('dim_id' => $member->getDimensionId(), 'member_id' => $member->getId(), 'select_node' => $select_node, 'expand_parent' => 1));
				}
								
				if (array_var($_POST, 'rest_genid')) evt_add('reload member restrictions', array_var($_POST, 'rest_genid'));
				if (array_var($_POST, 'prop_genid')) evt_add('reload member properties', array_var($_POST, 'prop_genid'));
				if (array_var($_GET, 'current') == 'overview-panel' && array_var($_GET, 'quick') ) {
					//ajx_current("reload");
				}
				
				ajx_current("back");
				
			}
		} catch (Exception $e) {
			flash_error($e->getMessage());
			ajx_current("empty");
		}

		}
	}
	
	/**
	 * @abstract Checks if for this member type exists a specific controller that handles the method passed by parameter 
	 * @param Member $member
	 * @param string $method
	 * @param integer $dim_id
	 * @param integer $type_id
	 * @param integer $parent_member_id
	 */
	private function get_overriden_url($member, $method, $dim_id=null, $type_id=null, $parent_member_id=null) {
		
		$t = ObjectTypes::instance()->findById($member->getObjectTypeId());
		if (!$t instanceof ObjectType && $type_id) {
			$t = ObjectTypes::instance()->findById($type_id);
		}
		if (!$t instanceof ObjectType) return null;
		
		$class_name = Env::getControllerClass($t->getName());
		$controller_exists = controller_exists($t->getName(), $t->getPluginId());
		
		if ($controller_exists) {
			Env::useController($t->getName());
			eval('$controller = new '.$class_name.'();');
		}
		if ($controller_exists && $t->getHandlerClass()!='' && $controller && method_exists($controller, $method)) {
			if ($method == 'add') {
				$params = array("dim_id" => $dim_id, "type" => $t->getId());
				if ($parent_member_id > 0) $params['parent'] = $parent_member_id;
				
				return get_url($t->getName(), $method, $params);
				
			} else {
				$params = array(
					"id" => $member->getObjectId() > 0 ? $member->getObjectId() : $member->getId(),
					"modal" => array_var($_REQUEST, 'modal', 0),
				);

				return get_url($t->getName(), $method, $params);
			}
		}
		
		return null;
	}
	
	
	
	
	function edit() {
		if (!can_manage_dimension_members(logged_user())) {
			flash_error(lang('no access permissions'));
			ajx_current("empty");
			return;
		}
		
		$member = Members::instance()->findById(get_id());
		if (!$member instanceof Member) {
			flash_error(lang('member dnx'));
			ajx_current("empty");
			return;
		}
		
		// check if exists a specific controller that handles this member edition (e.g.: customers)
		$overriden_edit_url = $this->get_overriden_url($member, 'edit');
		if (!is_null($overriden_edit_url)) {
			redirect_to($overriden_edit_url);
		}
		
		$ret = array();
		Hook::fire('check_additional_member_permissions', array('action' => 'edit', 'member' => $member, 'pg_ids' => logged_user()->getPermissionGroupIds()), $ret);
		if (count($ret) > 0 && !array_var($ret, 'ok')) {
			flash_error(array_var($ret, 'message'));
			ajx_current("empty");
			return;
		}
		
		$this->setTemplate('add');
		$member_data = array_var($_POST, 'member');
		
		if (!is_array($member_data)) {
			
			// New ! Permissions
			$permission_parameters = permission_member_form_parameters($member);
			tpl_assign('permission_parameters', $permission_parameters);
			//--
			
			tpl_assign("member", $member);
			$member_data['name'] = $member->getName();
			$member_data['description'] = $member->getDescription();
			
			$current_dimension = $member->getDimension();
			if (!$current_dimension instanceof Dimension) {
				flash_error("dimension dnx");
				ajx_current("empty");
				return;
			}
			tpl_assign("current_dimension", $current_dimension);
			
			$ot_ids = implode(",", DimensionObjectTypes::getObjectTypeIdsByDimension($current_dimension->getId()));
			$dimension_obj_types = ObjectTypes::instance()->findAll(array("conditions" => "`id` IN ($ot_ids)"));
			$dimension_obj_types_info = array();
			foreach ($dimension_obj_types as $ot) {
				$info = $ot->getArrayInfo(array('id', 'name', 'type'));
				$info['name'] = lang(array_var($info, 'name'));
				$dimension_obj_types_info[] = $info;
			}
			tpl_assign('dimension_obj_types', $dimension_obj_types_info);
			tpl_assign('obj_type_sel', $member->getObjectTypeId());
			
			tpl_assign('parents', self::getAssignableParents($member->getDimensionId(), $member->getObjectTypeId()));
			tpl_assign('parent_sel', $member->getParentMemberId());
			
			tpl_assign("member_data", $member_data);
			
			tpl_assign('can_change_type', false);
			
			$restricted_dim_defs = DimensionMemberRestrictionDefinitions::instance()->findAll(array("conditions" => array("`dimension_id` = ?", $member->getDimensionId())));
			$ot_with_restrictions = array();
			foreach($restricted_dim_defs as $rdef) {
				if (!isset($ot_with_restrictions[$rdef->getObjectTypeId()])) $ot_with_restrictions[$rdef->getObjectTypeId()] = true;
			}
			tpl_assign('ot_with_restrictions', $ot_with_restrictions);
			
			$associations = DimensionMemberAssociations::instance()->findAll(array("conditions" => array("`dimension_id` = ?", $member->getDimensionId())));
			$ot_with_associations = array();
			foreach($associations as $assoc) {
				if (!isset($ot_with_associations[$assoc->getObjectTypeId()])) $ot_with_associations[$assoc->getObjectTypeId()] = true;
			}
			tpl_assign('ot_with_associations', $ot_with_associations);
			
		} else {
			try {
				$old_parent = $member->getParentMemberId();
				
				$ok = $this->saveMember($member_data, $member, false);
				
				Env::useHelper('permissions');
				save_member_permissions_background(logged_user(), $member, array_var($_REQUEST, 'permissions'), $old_parent);
				
				if ($ok) {
					ApplicationLogs::createLog($member, ApplicationLogs::ACTION_EDIT);
					$ret = null;
					Hook::fire('after_edit_member', $member, $ret);
					//evt_add("reload dimension tree", array('dim_id' => $member->getDimensionId(), 'mid' => $member->getId(), 'pid' => $member->getParentMemberId()));
					evt_add("update dimension tree node", array('dim_id' => $member->getDimensionId(), 'member_id' => $member->getId()));
				}
			} catch (Exception $e) {
				flash_error($e->getMessage());
				ajx_current("empty");
			}
		}
	}
	
	/**
	 * Returns the associated members sent in the request as (property member id, association id) pairs.
	 *
	 * Two request shapes are supported:
	 *  - 'associated_member_pairs': an explicit list of array(property_member_id, association_id). Callers that
	 *    can link the same member through more than one association (e.g. the CSV import) must use this one.
	 *  - 'associated_members': the legacy member form map property_member_id => association_id. It cannot
	 *    represent a member linked through several associations, so only the last one would survive.
	 *
	 * @return array List of array($prop_member_id, $assoc_id).
	 */
	private static function getAssociatedMemberPairsFromRequest() {
		$pairs = array();
		
		$explicit_pairs = array_var($_POST, 'associated_member_pairs');
		if (is_array($explicit_pairs)) {
			foreach ($explicit_pairs as $pair) {
				if (!is_array($pair) || count($pair) < 2) continue;
				$pairs[] = array($pair[0], $pair[1]);
			}
			return $pairs;
		}
		
		foreach (array_var($_POST, 'associated_members', array()) as $prop_member_id => $assoc_id) {
			$pairs[] = array($prop_member_id, $assoc_id);
		}
		
		return $pairs;
	}
	
	
	function saveMember($member_data, Member $member, $is_new = true,$is_api_call = false) {
		/*if (!array_var($member_data, 'parent_member_id') && !SystemPermissions::userHasSystemPermission(logged_user(), 'can_manage_security')) {
			$ot = ObjectTypes::instance()->findById(array_var($member_data, 'object_type_id'));
			$ot_name = $ot instanceof ObjectType ? lang('the '.$ot->getName()) : ' ';
			throw new Exception(lang('you cant add member without security permissions', $ot_name));
		}*/
		
		$previous_data = array();
		
		try {
			DB::beginWork();
			if (!$is_new) {
				$old_parent = $member->getParentMemberId();
				
				$previous_data = $member->getDataForHistory();
			} else {
				$member->setObjectTypeId(array_var($member_data, 'object_type_id'));
			}
			
			/* @var $member Member */
			$object_type = ObjectTypes::instance()->findById($member->getObjectTypeId());
			
			if ($object_type->getType() == 'dimension_object') {
				$color_cp = CustomProperties::getCustomPropertyByCode($member->getObjectTypeId(), 'color_special');
				if ($color_cp instanceof CustomProperty) {
					if (isset($_REQUEST['object_custom_properties'][$color_cp->getId()]['color'])) {
						$member_data['color'] = $_REQUEST['object_custom_properties'][$color_cp->getId()]['color'];
					} else if (isset($_REQUEST['member_custom_properties'][$color_cp->getId()]['color'])) {
						$member_data['color'] = $_REQUEST['member_custom_properties'][$color_cp->getId()]['color'];
					}
				}
			}
			
			if (!isset($member_data['color']) && array_var($member_data, 'parent_member_id') > 0) {
				$p = Members::instance()->findById(array_var($member_data, 'parent_member_id'));
				$member_data['color'] = $p->getColor();
			}
			
			$member_data['name'] = trim(remove_css_and_scripts(array_var($member_data, 'name', '')));
			if (!$is_new && $member_data['name'] === '') {
				unset($member_data['name']);
			}
						
			$member->setFromAttributes($member_data);
			
			if (!$object_type instanceof ObjectType) {
				throw new Exception(lang("you must select a valid object type"));
			}
			
			if ($member->getParentMemberId() == 0) {
				$dot = DimensionObjectTypes::instance()->findById(array('dimension_id' => $member->getDimensionId(), 'object_type_id' => $member->getObjectTypeId()));
				if (!$dot->getIsRoot()) {
					throw new Exception(lang("member cannot be root", lang($object_type->getName())));
				}
				$member->setDepth(1);
			}
			else {
				$allowedParents = $this->getAssignableParents($member->getDimensionId(), $member->getObjectTypeId());
				if (!$is_new) $childrenIds = $member->getAllChildrenIds(true);
				$hasValidParent = false ;
				if ($member->getId() == $member->getParentMemberId() ||  (!$is_new && in_array($member->getParentMemberId(), $childrenIds))) {
					$p_name = $member->getParentMember() instanceof Member ? $member->getParentMember()->getName() : '';
					throw new Exception(lang("invalid parent member", $member_data['name'], $p_name));
				}
				foreach ($allowedParents as $parent) {
					if ( $parent['id'] == $member->getParentMemberId() ){
						$hasValidParent = true;	
						break ;
					}
				}
				if (!$hasValidParent){
					$p_name = $member->getParentMember() instanceof Member ? $member->getParentMember()->getName() : '';
					throw new Exception(lang("invalid parent member", $member_data['name'], $p_name));
				}
				$parent = Members::instance()->findById($member->getParentMemberId());
				if ($parent instanceof Member) $member->setDepth($parent->getDepth() + 1);
				else $member->setDepth(1);
			}
				
			$ret = array();
			if ($is_new) {
				Hook::fire('check_additional_member_permissions', array('action' => 'add', 'member' => $member, 'parent_member_id' => $member->getParentMemberId(), 'pg_ids' => logged_user()->getPermissionGroupIds()), $ret);
			} else {
				Hook::fire('check_additional_member_permissions', array('action' => 'edit', 'member' => $member, 'pg_ids' => logged_user()->getPermissionGroupIds()), $ret);
			}
			if (count($ret) > 0 && !array_var($ret, 'ok')) {
				throw new Exception(array_var($ret, 'message'));
			}
			
			$dimension_object = null;
			if ($object_type->getType() == 'dimension_object') {
				$handler_class = $object_type->getHandlerClass();
				if ($is_new || $member->getObjectId() == 0) {
					eval('$dimension_object = '.$handler_class.'::instance()->newDimensionObject();');
				} else {
					$dimension_object = Objects::findObject($member->getObjectId());
					if (!$dimension_object instanceof ContentDataObject) {
						eval('$dimension_object = '.$handler_class.'::instance()->newDimensionObject();');
					}
					$handler_class = get_class($dimension_object->manager());
				}
				if ($dimension_object) {
					$dimension_object->modifyMemberValidations($member);
					if (isset($member_data['dim_obj'])) {
						$dimension_obj_data = array_var($member_data, 'dim_obj');	
					} else {
						$dimension_obj_data = array_var($_POST, 'dim_obj');
					}
					if (!array_var($dimension_obj_data, 'name')) $dimension_obj_data['name'] = $member->getName();
					
					eval('$fields = '.$handler_class.'::instance()->getPublicColumns();');
					if (!isset($fields)) $fields = array();
					
					foreach ($fields as $field) {
						if (array_var($field, 'type') == DATA_TYPE_DATETIME) {
							$dimension_obj_data[$field['col']] = getDateValue($dimension_obj_data[$field['col']]);
						}
					}
					
					$dimension_object->setFromAttributes($dimension_obj_data, $member);
					$dimension_object->save();
					$member->setObjectId($dimension_object->getId());
					$member->save();
					Hook::fire("after_add_dimension_object_member", array('member' => $member, 'is_new' => $is_new, 
						'dimension_object' => $dimension_object, 'dimension_obj_data' => $dimension_obj_data), $null);
				}
			} else {
				$member->save();
				
			}
			
			// add custom properties
			if (Plugins::instance()->isActivePlugin('member_custom_properties')) {
				$mcp_controller = new MemberCustomPropertiesController();
				$mcp_controller->add_custom_properties($member, $dimension_object);
			}
			
			// save associated members
			save_associated_dimension_members(array('member' => $member, 'request' => $_REQUEST, 'is_new' => $is_new));


			// build name to display, based on properties and relations, we do it here after saving everything needed
			$display_name = build_member_display_name($member);
			$member->setDisplayName($display_name);
			$member->save();

			// recalculate the display name of the members whose names depend on this member
			recalculate_related_members_display_name($member);

			// Other dimensions member restrictions
			$restricted_members = array_var($_POST, 'restricted_members');
			if (is_array($restricted_members)) {
				MemberRestrictions::instance()->clearRestrictions($member->getId());
				foreach ($restricted_members as $dim_id => $dim_members) {
					foreach ($dim_members as $mem_id => $member_restrictions) {
						
						$restricted = isset($member_restrictions['restricted']);
						if ($restricted) {
							$order_num = array_var($member_restrictions, 'order_num', 0);
							
							$member_restriction = new MemberRestriction();
							$member_restriction->setMemberId($member->getId());
							$member_restriction->setRestrictedMemberId($mem_id);
							$member_restriction->setOrder($order_num);
							$member_restriction->save();
						}
					}
				}
			}
			
			// Save member property members (also check for required associations)
			if (array_var($_POST, 'save_properties')) {
				$required_association_ids = DimensionMemberAssociations::getRequiredAssociatations($member->getDimensionId(), $member->getObjectTypeId(), true);
				$missing_req_association_ids = array_fill_keys($required_association_ids, true);
				
				// if keeps record change is_active, if not delete record
				$old_properties = MemberPropertyMembers::getAssociatedPropertiesForMember($member->getId());
				foreach ($old_properties as $property){
					$association = DimensionMemberAssociations::instance()->findById($property->getAssociationId());
					if (!$association->getKeepsRecord()){
						$property->delete();
					}
				}
				

				$new_properties = array();
				$associated_member_pairs = self::getAssociatedMemberPairsFromRequest();
				
				foreach($associated_member_pairs as $associated_member_pair) {
					list($prop_member_id, $assoc_id) = $associated_member_pair;
					$active_association = null;
					
					if (isset($missing_req_association_ids[$assoc_id])) $missing_req_association_ids[$assoc_id] = false;
					
					$conditions = "`association_id` = $assoc_id AND `member_id` = ".$member->getId()." AND `is_active` = 1";
					
					$active_associations = MemberPropertyMembers::instance()->find(array('conditions'=>$conditions));
                    
                    if(null === $active_associations) {
                        $active_associations = [];
                    } else {
                        if (count($active_associations)>0) $active_association = $active_associations[0];
                    }
					
					$association = DimensionMemberAssociations::instance()->findById($assoc_id);
					if ($active_association instanceof MemberPropertyMember){
						if ($active_association->getPropertyMemberId() != $prop_member_id){
							if ($association->getKeepsRecord()){
								$active_association->setIsActive(false);
								$active_association->save();
							}
							// save current association
							$mpm = new MemberPropertyMember();
							$mpm->setAssociationId($assoc_id);
							$mpm->setMemberId($member->getId());
							$mpm->setPropertyMemberId($prop_member_id);
							$mpm->setIsActive(true);
							$mpm->save();
							$new_properties[] =  $mpm;
						}
					}
					else{
						// save current association
						$mpm = new MemberPropertyMember();
						$mpm->setAssociationId($assoc_id);
						$mpm->setMemberId($member->getId());
						$mpm->setPropertyMemberId($prop_member_id);
						$mpm->setIsActive(true);
						$mpm->save();
						$new_properties[] =  $mpm;
					}
				}
				
				$missing_names = array();
				$missing_count = 0;
				foreach ($missing_req_association_ids as $assoc => $missing) {
					if (!$missing) continue;
					$missing_count++;
					$assoc_instance = DimensionMemberAssociations::instance()->findById($assoc);
					if ($assoc_instance instanceof DimensionMemberAssociation) {
						$assoc_dim = Dimensions::getDimensionById($assoc_instance->getAssociatedDimensionMemberAssociationId());
						if ($assoc_dim instanceof Dimension) {
							if (!in_array($assoc_dim->getName(), $missing_names)) $missing_names[] = $assoc_dim->getName();
						}
					}
				}
				if ($missing_count > 0) {
					throw new Exception(lang("missing required associations", implode(", ", $missing_names)));
				}
				
				$args = array($member, $old_properties, $new_properties);
				Hook::fire('edit_member_properties', $args, $ret);
			}
			
			$associated_members = array_var($_POST, 'associated_members', array());
			$ret = null;
			Hook::fire('after_member_save', array(
				'member' => $member,
				'previous_data' => $previous_data,
				'is_new' => $is_new,
				'associated_members' => $associated_members
			), $ret);
			
			if ($is_new) {
				// set all permissions for the creator
				$dimension = $member->getDimension();

				$changed_pgs = array();

				$allowed_object_types = array();
				$dim_obj_types = $dimension->getAllowedObjectTypeContents();
				foreach ($dim_obj_types as $dim_obj_type) {
					// To draw a row for each object type of the dimension
					if (!in_array($dim_obj_type->getContentObjectTypeId(), $allowed_object_types) && $dim_obj_type->getDimensionObjectTypeId() == $member->getObjectTypeId()) {
						$allowed_object_types[] = $dim_obj_type->getContentObjectTypeId();
					}
				}
				$allowed_object_types[]=$object_type->getId();
				foreach ($allowed_object_types as $ot) {
					$cmp = ContactMemberPermissions::instance()->findOne(array('conditions' => 'permission_group_id = '.logged_user()->getPermissionGroupId().' AND member_id = '.$member->getId().' AND object_type_id = '.$ot));
					if (!$cmp instanceof ContactMemberPermission) {
						$cmp = new ContactMemberPermission();
						$cmp->setPermissionGroupId(logged_user()->getPermissionGroupId());
						$cmp->setMemberId($member->getId());
						$cmp->setObjectTypeId($ot);
					}
					$cmp->setCanWrite(1);
					$cmp->setCanDelete(1);
					$cmp->save();

					$changed_pgs[$cmp->getPermissionGroupId()] = $cmp->getPermissionGroupId();
				}
				
				// set all permissions for permission groups that has allow all in the dimension
				$permission_groups = ContactDimensionPermissions::instance()->findAll(array("conditions" => array("`dimension_id` = ? AND `permission_type` = 'allow all'", $dimension->getId())));
				if (is_array($permission_groups)) {
					foreach ($permission_groups as $pg) {
						foreach ($allowed_object_types as $ot) {
							$cmp = ContactMemberPermissions::instance()->findById(array('permission_group_id' => $pg->getPermissionGroupId(), 'member_id' => $member->getId(), 'object_type_id' => $ot));
							if (!$cmp instanceof ContactMemberPermission) {
								$cmp = new ContactMemberPermission();
								$cmp->setPermissionGroupId($pg->getPermissionGroupId());
								$cmp->setMemberId($member->getId());
								$cmp->setObjectTypeId($ot);
							}
							$cmp->setCanWrite(1);
							$cmp->setCanDelete(1);
							$cmp->save();
						}

						$changed_pgs[$pg->getPermissionGroupId()] = $pg->getPermissionGroupId();
					}
				}
				
				// Inherit permissions from parent node, if they are not already set
				if ( $member->getDepth() && $member->getParentMember() ) {
					$parentNodeId = $member->getParentMember()->getId();
					$condition = "member_id = $parentNodeId" ;
					foreach ( ContactMemberPermissions::instance()->findAll(array("conditions"=>$condition)) as $parentPermission ){
						/* @var $parentPermission ContactMemberPermission */
						$g = $parentPermission->getPermissionGroupId() ;
						$t = $parentPermission->getObjectTypeId() ;
						$w = $parentPermission->getCanWrite() ;
						$d = $parentPermission->getCanDelete() ;
						$existsCondition = "member_id = ".$member->getId()." AND permission_group_id= $g AND object_type_id = $t";
						if (!ContactMemberPermissions::instance()->count(array("conditions"=>$existsCondition))){
							$newPermission = new ContactMemberPermission();
							$newPermission->setPermissionGroupId($g);
							$newPermission->setObjectTypeId($t);
							$newPermission->setCanWrite($w);
							$newPermission->setCanDelete($d);
							$newPermission->setMemberId($member->getId());
							$newPermission->save();

							$changed_pgs[$parentPermission->getPermissionGroupId()] = $parentPermission->getPermissionGroupId();
						}
					}
				}

				//Update Contact Member cache
				$contactMemberCacheController = new ContactMemberCacheController();
				$contactMemberCacheController->afterMemberPermissionChanged(array('changed_pgs' => $changed_pgs, 'member' => $member));

				// Fill sharing table if is a dimension object (after permission creation);
				if (isset($dimension_object) && $dimension_object instanceof ContentDataObject) {
					$dimension_object->addToSharingTable();
					$dimension_object->addToSearchableObjects();
				}
				
			} else {
				
				// if parent changed 
				if ($old_parent != $member->getParentMemberId()) {
					Env::useHelper('dimension');
					update_all_childs_depths($member, $old_parent);
					
					evt_add('member parent changed', array('m' => $member->getId(), 'p' => $member->getParentMemberId(), 'op' => $old_parent, 'd' => $member->getDimensionId()));
				}
				
				// if member name has changed, then update searchable_objects in associations records with this member
				if (isset($previous_data['original_member_data'])
						&& $previous_data['original_member_data']['name'] != $member->getName()) {

					DB::execute("
						UPDATE ".TABLE_PREFIX."searchable_objects
						SET content=".DB::escape($member->getName())."
						WHERE assoc_member_id=".$member->getId()."
					");
				}
			}

			
			DB::commit();
			
			$ret = null;
			Hook::fire('after_member_save_and_commit', array('member' => $member, 'is_new' => $is_new), $ret);

            if(!$is_api_call){
				$object_type_name = ObjectTypes::instance()->findById($member->getObjectTypeId())->getObjectTypeName();
				if ($is_new) {
					flash_success(lang('success add member', $object_type_name, $member->getDisplayName()));
				} else {
					flash_success(lang('success edit member', $object_type_name, $member->getDisplayName()));
				}
                ajx_current("back");
                if (array_var($_REQUEST, 'modal')) {
                    evt_add("reload current panel");
                }
            }
			// Add od to array on new members
			if ($is_new) {
				$member_data['member_id'] = $member->getId();
			}
			$member_data['archived'] = $member->getArchivedById();
			$member_data['path'] = trim(clean($member->getPath()));
			$member_data['ico'] = $member->getIconClass();
			if (isset($allowed_object_types) && is_array($allowed_object_types)) {
				$member_data['perms'] = array();
				foreach ($allowed_object_types as $ot_id) $member_data['perms'][$ot_id] = true;
			}
            if(!$is_api_call){
			    evt_add("after member save", $member_data);
            }
			return $member;
		} catch (Exception $e) {
			DB::rollback();
		    if($is_api_call){
		        return $e->getMessage();
            }
			flash_error($e->getMessage());
			throw $e;
			ajx_current("empty");
		}
	}
	
	function delete_multiple() {
		if(!can_manage_dimension_members(logged_user())) {
			flash_error(lang('no access permissions'));
			ajx_current("empty");
			return;
		}
		
		$member_ids_csv = array_var($_REQUEST, 'id');
		$member_ids = explode(',', $member_ids_csv);
		$member_ids = array_filter($member_ids, 'is_numeric');
		
		// get object type name
		$member_type_name = 'members';
		if (count($member_ids) > 0) {
			$tmp_member = Members::instance()->findById($member_ids[0]);
			if ($tmp_member instanceof Member) {
				$ot = ObjectTypes::instance()->findById($tmp_member->getObjectTypeId());
				if ($ot instanceof ObjectType) {
					$member_type_name = $ot->getPluralObjectTypeName();
				}
			}
		}
			
		$deleted_count = 0;
		$not_deleted_count = 0;
		
		try {
			DB::beginWork();
			
			foreach ($member_ids as $member_id) {
				$ok = $this->delete($member_id);
				if ($ok) $deleted_count++;
				else $not_deleted_count++;
			}
			
			DB::commit();
			
		} catch (Exception $e) {
			DB::rollback();
			// let plugins undo external side effects of the rolled back deletions (e.g. QuickBooks)
			$ignored = null;
			Hook::fire('member_delete_failed', array('member' => null, 'exception' => $e), $ignored);
			flash_error($e->getMessage());
			ajx_current("empty");
			return;
		}
		
		if ($not_deleted_count == 0) {
			flash_success(lang('x members deleted', $member_type_name, $deleted_count));
		} else {
			flash_success(lang('x members deleted y members not deleted', $member_type_name, $deleted_count, $not_deleted_count));
		}
		
		ajx_current("reload");
	}
	
	function delete($id = null) {
		if(!can_manage_dimension_members(logged_user())) {
			flash_error(lang('no access permissions'));
			ajx_current("empty");
			return;
		}
		
		if (is_null($id)) {
			$member = Members::instance()->findById(get_id());
			$show_messages = true;
			$use_transaction = true;
		} else {
			$member = Members::instance()->findById($id);
			$show_messages = false;
			$use_transaction = false;
		}
		if (!$member instanceof Member) {
			ajx_current("empty");
			return;
		}
		
		$ret = array();
		Hook::fire('check_additional_member_permissions', array('action' => 'delete', 'member' => $member, 'pg_ids' => logged_user()->getPermissionGroupIds()), $ret);
		if (count($ret) > 0 && !array_var($ret, 'ok')) {
			flash_error(array_var($ret, 'message'));
			ajx_current("empty");
			return;
		}
		
		try {
			
			if ($use_transaction) {
				DB::beginWork();
			}
			
			if (!$member->canBeDeleted($error_message)) {
				throw new Exception($error_message);
			}
			$dim_id = $member->getDimensionId();
			
			// Remove from sharing table
			$sqlDeleteSharingTable = "DELETE sh FROM `".TABLE_PREFIX."sharing_table` sh
										LEFT JOIN `".TABLE_PREFIX."object_members` om
										ON        om.object_id = sh.object_id
										WHERE     om.member_id = ".$member->getId()." AND om.is_optimization = 0;";
			
			// commented bacause triggers a lock wait timeout in large databases
			//DB::execute($sqlDeleteSharingTable);
			
			$affectedObjectsRows = DB::executeAll(
				"SELECT DISTINCT(om.object_id) AS object_id 
				 FROM " . TABLE_PREFIX . "object_members om
				 INNER JOIN " . TABLE_PREFIX . "objects o ON om.object_id = o.id
				 INNER JOIN " . TABLE_PREFIX . "object_types ot ON o.object_type_id = ot.id
				 WHERE om.member_id = " . $member->getId() . "
				   AND om.is_optimization = 0
				   AND ot.type != 'dimension_object'
				   AND NOT (
					 ot.type = 'located'
					 AND (ot.name = 'report' OR ot.name = 'template')
				   )"
			);


			if (is_array($affectedObjectsRows) && count($affectedObjectsRows) > 0) {
				// build an array with all the affected object ids
				$all_affeceted_object_ids = array();
				foreach ( $affectedObjectsRows as $row ) {
					$all_affeceted_object_ids[] = $row['object_id'];
				}
				
				$trash_objects_in_member = array_var($_REQUEST, 'trash_objects_in_member');
				set_user_config_option('trash_objects_in_member_after_delete', $trash_objects_in_member);
				
				$user_ids = array_flat(DB::executeAll("SELECT object_id FROM ".TABLE_PREFIX."contacts WHERE user_type > 0"));
				
				if ($trash_objects_in_member) {
					/** 
					 * Calculate which objects cannot be trashed
					 * 1) users
					 * 2) objects classified in other members of dimensions that defines permissions
					 */
					$object_ids_to_keep = array();
					$sql_start = 0;
					$sql_limit = 100000;
					$continue_query = true;
					
					$affected_ids_sql = "";
					if (count($all_affeceted_object_ids) > 0) {
						$affected_ids_sql = "AND om.object_id IN (".implode(',',$all_affeceted_object_ids).")";
					}
					
					// collect the results in batches to prevent high memory usage
					while ($continue_query) {
						$object_ids_to_keep_sql = "
							SELECT distinct(om.object_id) 
							FROM ".TABLE_PREFIX."object_members om 
							INNER JOIN ".TABLE_PREFIX."members m on m.id=om.member_id
							INNER JOIN ".TABLE_PREFIX."dimensions d on d.id=m.dimension_id
							INNER JOIN ".TABLE_PREFIX."objects o on o.id=om.object_id
							LEFT JOIN ".TABLE_PREFIX."contacts c on c.object_id=o.id
							WHERE 
								om.member_id<>".$member->getId()." AND om.is_optimization=0
								AND d.defines_permissions=1 AND d.code<>'feng_persons'
								AND (c.user_type IS NULL OR c.user_type>0)
								$affected_ids_sql
							LIMIT $sql_start, $sql_limit
						";
						
						$more_ids = array_flat(DB::executeAll($object_ids_to_keep_sql));
						$object_ids_to_keep = array_merge($object_ids_to_keep, $more_ids);
						
						$sql_start += $sql_limit;
						$continue_query = count($more_ids) == $sql_limit;
					}
					
					// ensure that no user is going to be trashed
					$object_ids_to_keep = array_merge($object_ids_to_keep, $user_ids);

					// ensure that no reports, templates, template tasks or template milestones are going to be trashed
					$template_and_report_obj_rows = DB::executeAll("
						SELECT id FROM ".TABLE_PREFIX."objects 
						WHERE object_type_id IN (
							SELECT id FROM ".TABLE_PREFIX."object_types 
							WHERE name IN ('template', 'report', 'template_task', 'template_milestone')
						);
					");
					$template_and_report_obj_ids = $template_and_report_obj_rows ? array_flat($template_and_report_obj_rows) : array();
					$object_ids_to_keep = array_merge($object_ids_to_keep, $template_and_report_obj_ids);

					// also exclude contacts that are used in any custom property
					$contact_ids_in_cp_sql = "
						SELECT DISTINCT cpv.`value` 
						FROM ".TABLE_PREFIX."custom_property_values cpv
						INNER JOIN ".TABLE_PREFIX."custom_properties cp ON cp.id=cpv.custom_property_id
						WHERE cpv.`value` != '' AND cp.`type` = 'contact'
					";
					$contact_ids_rows = DB::executeAll($contact_ids_in_cp_sql);
					$contact_ids_in_cp = $contact_ids_rows ? array_flat($contact_ids_rows) : array();
					$object_ids_to_keep = array_merge($object_ids_to_keep, $contact_ids_in_cp);

					// let plugins specify which other objects can't be deleted (such as client's contact info, etc.)
					Hook::fire('member_delete_more_objects_to_keep', array('member'=>$member), $object_ids_to_keep);
					
					// calculate the object ids that can be trashed
					$object_ids_to_trash = array_diff($all_affeceted_object_ids, $object_ids_to_keep);
					
					if (count($object_ids_to_trash) > 0) {
						$now_str = DateTimeValueLib::now()->toMySQL();
						// mark objects as trashed
						DB::execute("UPDATE ".TABLE_PREFIX."objects 
							SET trashed_by_id=".logged_user()->getId().",
								trashed_on='$now_str'
							WHERE id IN (".implode(',', $object_ids_to_trash).")");
						
						// add entries in application_logs for each trashed object
						$app_logs_columns = array('taken_by_id', 'rel_object_id', 'object_name', 'created_on', 'created_by_id', 'action', 'log_data');
						$app_logs_rows = array();
						foreach ($object_ids_to_trash as $oid) {
							$app_logs_rows[] = array(logged_user()->getId(), $oid, '', $now_str, logged_user()->getId(), 'trash', 'trashed when deleting member '.$member->getId());
						}
						
						massiveInsert(TABLE_PREFIX."application_logs", $app_logs_columns, $app_logs_rows, 500);
					}
				} else {

					// set parent member's is_optimization column to 0 for all objects that are classified in this member
					$parent_id = $member->getParentMemberId();
					if ($parent_id > 0 && count($all_affeceted_object_ids) > 0) {
						DB::execute("
							UPDATE ".TABLE_PREFIX."object_members
							SET is_optimization = 0
							WHERE member_id='$parent_id' AND is_optimization=1
							AND object_id IN (".implode(',',$all_affeceted_object_ids).")
						");
					}

				}
				
				// recalculate sharing table for all the affected objects, exclude users
				$ids_to_recalculate_cache = array_diff($all_affeceted_object_ids, $user_ids);
				$ids_str = implode(',', $ids_to_recalculate_cache);
				
				add_multilple_objects_to_sharing_table($ids_str, logged_user());
			}
			
			// remove member associations
			MemberPropertyMembers::instance()->delete('member_id = '.$member->getId().' OR property_member_id = '.$member->getId());
			MemberRestrictions::instance()->delete('member_id = '.$member->getId().' OR restricted_member_id = '.$member->getId());
			
			// remove from permissions tables
			ContactMemberPermissions::instance()->delete('member_id = '.$member->getId());
			PermissionContexts::instance()->delete('member_id = '.$member->getId());
			
			// remove associated content object
			if ($member->getObjectId() > 0) {
				$mobj = Objects::findObject($member->getObjectId());
				if ($mobj instanceof ContentDataObject) $mobj->delete();
			}

			// delete object custom property values
			if ($member->getObjectId() > 0) {
				$m_object_id = $member->getObjectId();
				CustomPropertyValues::instance()->delete('object_id = '.$m_object_id);
			}
			
			// delete from object_members
			ObjectMembers::instance()->delete('member_id = '.$member->getId());
			
			Hook::fire('delete_member', $member, $ret);

			$parent_id = $member->getParentMemberId();
			
			$ok = $member->delete(false);
			if ($ok) {
				// After deleting, reload and expand/select the deleted member's parent
				evt_add("reload dimension tree", array('dim_id' => $dim_id, 'node' => $parent_id));
			}
			
			if ($use_transaction) {
				DB::commit();
			}
			
			if ($show_messages) {
				flash_success(lang('success delete member', $member->getName()));
			}
			if (get_id('start')) {
				ajx_current("start");
			} else {
				if (get_id('dont_reload')) {
					ajx_current("empty");
				} else {
					ajx_current("reload");
				}
			}
			return true;
		} catch (Exception $e) {
			if ($use_transaction) {
				DB::rollback();
				// let plugins undo external side effects of the rolled back deletion (e.g. QuickBooks)
				$ignored = null;
				Hook::fire('member_delete_failed', array('member' => $member, 'exception' => $e), $ignored);
			} else {
				throw $e;
			}
			if ($show_messages) {
				flash_error($e->getMessage());
			}
			ajx_current("empty");
		}
	}
        
	function get_dimension_object_fields() {
		ajx_current("empty");
		if (!can_manage_dimension_members(logged_user())) {
			flash_error(lang('no access permissions'));
			return;
		}
		
		$object_type = ObjectTypes::instance()->findById(get_id());
		if (!$object_type instanceof ObjectType) {
			flash_error(lang('object type dnx'));
			return;
		}
		
		$handler_class = $object_type->getHandlerClass();
		eval('$fields = '.$handler_class.'::instance()->getPublicColumns();');
		
		if (get_id('mem_id') > 0) {
			$date_format = user_config_option('date_format');
			$member = Members::instance()->findById(get_id('mem_id'));
			if ($member instanceof Member) {
				$dim_obj = Objects::findObject($member->getObjectId());
			}
			if (isset($dim_obj) && !is_null($dim_obj)) {
				foreach($fields as &$field) {
					$value = $dim_obj->getColumnValue($field['col']);
					if ($field['type'] == DATA_TYPE_DATETIME && $value instanceOf DateTimeValue) {
					  	$value = $value->format($date_format);
					}
					$field['val'] = $value;
				}
			}
		} else {
			// inherit color from parent
			$color_columns = array();
			foreach ($fields as $f) {
				if ($f['type'] == DATA_TYPE_WSCOLOR) {
					$color_columns[] = $f['col'];
				}
			}
			$parent_id = get_id('parent_id');
			if (count($color_columns) > 0 && $parent_id > 0) {
				$parent_member = Members::instance()->findById($parent_id);
				if ($parent_member instanceof Member) {
					$dimension_object = Objects::findObject($parent_member->getObjectId());
					if ($dimension_object instanceof ContentDataObject) {
						foreach ($color_columns as $col) {
							foreach ($fields as &$f) {
								if ($f['col'] == $col && $dimension_object->columnExists($col)) {
									$f['val'] = $dimension_object->getColumnValue($col);
								}
							}
						}
					}
				}
			}
		}

		$data = array( 'fields' => $fields, 'title' => lang($object_type->getName()) );
		
		ajx_extra_data($data);
	}
	
	function get_dimensions_for_restrictions() {
		if(!can_manage_dimension_members(logged_user())) {
			flash_error(lang('no access permissions'));
			ajx_current("empty");
			return;
		}
		
		$dim_id = get_id();
		$obj_type = get_id('otype');
		
		$restricted_dim_defs = DimensionMemberRestrictionDefinitions::instance()->findAll(array("conditions" => array("`dimension_id` = ? AND `object_type_id` = ?", $dim_id, $obj_type)));
		$restricted_ids_csv = "";
		$orderable_dimensions_otypes = array();
		foreach($restricted_dim_defs as $def) {
			$restricted_ids_csv .= ($restricted_ids_csv == "" ? "" : ",") . $def->getRestrictedDimensionId();
			if ($def->getIsOrderable()) 
				$orderable_dimensions_otypes[] = $def->getRestrictedDimensionId() . "_" . $def->getRestrictedObjectTypeId();
		}
		if ($restricted_ids_csv == "") $restricted_ids_csv = "0";
		$dimensions = Dimensions::instance()->findAll(array("conditions" => array("`id` <> ? AND `id` IN ($restricted_ids_csv)", $dim_id)));

		$childs_info = array();
		$members = array();
		foreach($dimensions as $dim) {
			$root_members = Members::instance()->findAll(array('conditions' => array('`dimension_id`=? AND `parent_member_id`=0', $dim->getId()), 'order' => '`name` ASC'));
			foreach ($root_members as $mem) {
				$members[$dim->getId()][] = $mem;
				$members[$dim->getId()] = array_merge($members[$dim->getId()], $mem->getAllChildrenSorted());
			}
			//generate child array info
			foreach($members[$dim->getId()] as $pmember) {
				$childs_info[] = array("p" => $pmember->getID(), "ch" => $pmember->getAllChildrenIds(), "d" => $pmember->getDimensionId());
			}
		}
		ajx_extra_data(array('childs' => $childs_info));
		
		$orderable_members = array();
		foreach ($members as $d => $dim_members) {
			foreach ($dim_members as $mem) {
				if (in_array($d."_".$mem->getObjectTypeId(), $orderable_dimensions_otypes)) $orderable_members[] = $mem->getId();
			}
		}
		
		$member_id = get_id('mem_id');
		if ($member_id > 0) {
			// actual restrictions
			$restrictions_info = array();
			$restrictions = MemberRestrictions::instance()->findAll(array("conditions" => array("`member_id` = ?", $member_id)));
			foreach ($restrictions as $rest) {
				$restrictions_info[$rest->getRestrictedMemberId()] = $rest->getOrder();
			}
			tpl_assign('restrictions', $restrictions_info);
			
			$actual_order_info = array();
			$actual_order = array_keys($restrictions_info);
			foreach($actual_order as $mem_id) {
				$break = false;
				foreach ($members as $d => $dim_members) {
					foreach ($dim_members as $member) {
						if ($member->getId() == $mem_id) {
							$actual_order_info[] = array('dim'=>$d, 'mem'=>$mem_id, 'parent' => $member->getParentMemberId());
							$break = true;
							break;
						}
					}
					if ($break) break;
				}
			}
			ajx_extra_data(array('actual_order' => $actual_order_info));
		}
		
		tpl_assign('genid', array_var($_GET, 'genid'));
		tpl_assign('members', $members);
		tpl_assign('dimensions', $dimensions);
		tpl_assign('orderable_dimensions_otypes', $orderable_dimensions_otypes);
		
		ajx_extra_data(array('ord_members' => $orderable_members));

		$this->setTemplate('dim_restrictions');
	}
	
	
	
	function get_dimensions_for_properties() {
		if(!can_manage_dimension_members(logged_user())) {
			flash_error(lang('no access permissions'));
			ajx_current("empty");
			return;
		}
		
		$dim_id = get_id();
		$obj_type = get_id('otype');
		$parent_id = get_id('parent');
		
		if ($parent_id == 0) {
			$dim_obj_type = DimensionObjectTypes::instance()->findById(array('dimension_id' => $dim_id, 'object_type_id' => $obj_type));
			if (!$dim_obj_type->getIsRoot()) {
				flash_error(lang('parent member must be selected to set properties'));
				ajx_current("empty");
				return;
			}
		}
		
		$dimensions = array();
		$associations_info = array();
		$associations_info_tmp = array();
		$member_parents = array();
		
		$associations = DimensionMemberAssociations::getAssociatations($dim_id, $obj_type);
		foreach ($associations as $assoc) {
			if (Plugins::instance()->isActivePlugin('core_dimensions') && config_option('hide_people_vinculations')) {
				$persons_dim = Dimensions::findByCode('feng_persons');
				if ($assoc->getAssociatedDimensionMemberAssociationId() == $persons_dim->getId()) {
					continue;
				}
			}
			$assoc_info = array('id' => $assoc->getId(), 'required' => $assoc->getIsRequired(), 'multi' => $assoc->getIsMultiple(), 'ot' => $assoc->getAssociatedObjectType());
			$assoc_info['members'] = Members::getByDimensionObjType($assoc->getAssociatedDimensionMemberAssociationId(), $assoc->getAssociatedObjectType());
			
			$ot = ObjectTypes::instance()->findById($assoc->getAssociatedObjectType());
			$assoc_info['ot_name'] = $ot->getName();
			
			if (!isset($associations_info_tmp[$assoc->getAssociatedDimensionMemberAssociationId()])) {
				$associations_info_tmp[$assoc->getAssociatedDimensionMemberAssociationId()] = array();
				$dimensions[] = Dimensions::getDimensionById($assoc->getAssociatedDimensionMemberAssociationId());
			}
			$associations_info_tmp[$assoc->getAssociatedDimensionMemberAssociationId()][] = $assoc_info;
		}
		
		// check for restrictions
		if ($parent_id > 0) {
			$parent = Members::instance()->findById($parent_id);
			$all_parents = $parent->getAllParentMembersInHierarchy();
			$all_parent_ids = array($parent_id);
			foreach ($all_parents as $p) $all_parent_ids[] = $p->getId();
		} else {
			$all_parent_ids = array(0);
		}
		
		$all_property_members = array();
		
		foreach ($associations_info_tmp as $assoc_dim => $ot_infos) {
			
			foreach ($ot_infos as $info) {
				$restriction_defs = DimensionMemberRestrictionDefinitions::instance()->findAll(array("conditions" => "`dimension_id` = $dim_id AND `restricted_dimension_id` = $assoc_dim 
					AND `restricted_object_type_id` = ".$info['ot']));
				
				if (!is_array($restriction_defs) || count($restriction_defs) == 0) {
					// no restriction definitions => include all members
					$associations_info[$assoc_dim][] = $info;
					$restricted_dimensions[$assoc_dim] = false;
				} else {
					// restriction definition found => filter members
					$restricted_dimensions[$assoc_dim] = true;
					$restrictions = array();
					$rest_members = array();
					$conditions = "";
					foreach ($restriction_defs as $rdef) {
						
						$conditions = "`restricted_member_id` IN (SELECT `id` FROM ".Members::instance()->getTableName(true)." WHERE 
							`object_type_id` = ".$rdef->getRestrictedObjectTypeId()." AND `dimension_id` = $assoc_dim) AND `member_id` IN (".implode(",", $all_parent_ids).")";

						$restrictions[] = MemberRestrictions::instance()->findAll(array("conditions" => $conditions));
					}
					
					$to_intersect = array();
					foreach ($restrictions as $k => $rests) {
						$to_intersect[$k] = array();
						foreach ($rests as $rest) {
							$to_intersect[$k][] = $rest->getRestrictedMemberId();
						}
						if (count($to_intersect[$k]) == 0) unset($to_intersect[$k]);
					}
					
					$apply_filter = true;
			    	$intersection = array_var($to_intersect, 0, array());
			    	if (count($to_intersect) > 1) {
			    		$k = 1;
			    		while ($k < count($to_intersect)) {
			    			$intersection = array_intersect($intersection, $to_intersect[$k++]);
			    		}
			    	} else if (count($to_intersect) == 0) {
			    		// no restrictions found for members
			    		$apply_filter = false;
			    	}
			    	
					if ($apply_filter) 
						$rest_members = Members::instance()->findAll(array("conditions" => "`id` IN (".implode(",", $intersection).")"));
					else 
						$rest_members = $info['members'];
					
					$new_info = $info;
					$new_info['members'] = $rest_members;
					$associations_info[$assoc_dim][] = $new_info;
					
					foreach ($rest_members as $member) {
						if (!isset($member_parents[$assoc_dim])) $member_parents[$assoc_dim] = array();
						if ($member->getParentMemberId() > 0) {
							$member_parents[$assoc_dim][$member->getId()] = $member->getParentMemberId();
						}
					}
				}
			}
		}
		
		foreach ($associations_info as $assoc_dim => $ot_infos) {
			foreach ($ot_infos as $info) {
				foreach ($info['members'] as $mem) $all_property_members[] = $mem->getId();
			}
		}
		
		// para cada $info['ot'] ver si en el resultado hay miembros que los restringen
		foreach ($associations_info as $assoc_dim => &$ot_infos) {
			foreach ($ot_infos as &$info) {
				$restriction_defs = DimensionMemberRestrictionDefinitions::instance()->findAll(array("conditions" => "`restricted_dimension_id` = $assoc_dim 
					AND `restricted_object_type_id` = ".$info['ot']));

				$restrictions = array();
				foreach ($restriction_defs as $rdef) {
					$restrictions_tmp = MemberRestrictions::instance()->findAll(array("conditions" => "`member_id` IN (
						SELECT `id` FROM ".Members::instance()->getTableName(true)." WHERE `dimension_id` = ".$rdef->getDimensionId()." AND `object_type_id` = ".$rdef->getObjectTypeId()." AND `id` IN (".implode(",", $all_property_members)."))"));
					
					$restrictions = array_merge($restrictions, $restrictions_tmp);
				}
				
				$restricted_ids = array();
				if (count($restrictions) == 0) continue;
				
				foreach ($restrictions as $rest) $restricted_ids[] = $rest->getRestrictedMemberId();
				$tmp = array();
				foreach ($info['members'] as $rmem) {
					if (in_array($rmem->getId(), $restricted_ids)) $tmp[] = $rmem;
				}
				$info['members'] = $tmp;
			}
		}

		
		$req_dimensions = array();
		foreach ($associations_info as $assoc_dim => &$ot_infos) {
			$required_count = 0;
			foreach ($ot_infos as &$info) {
				if ($info['required']) $required_count++;
			}
			$req_dimensions[$assoc_dim] = $required_count > 0;
		}

		$member_id = get_id('mem_id');
		$actual_associations_info = array();
		if ($member_id > 0) {
			// actual associations
			$actual_associations = MemberPropertyMembers::getAssociatedPropertiesForMember($member_id);
			foreach ($actual_associations as $actual_assoc) {
				$actual_associations_info[$actual_assoc->getPropertyMemberId()] = true;
			}
		}
		
		tpl_assign('genid', array_var($_GET, 'genid'));
		tpl_assign('dimensions', $dimensions);
		tpl_assign('associations', $associations_info);
		tpl_assign('actual_associations', $actual_associations_info);
		tpl_assign('req_dimensions', $req_dimensions);
		tpl_assign('restricted_dimensions', isset($restricted_dimensions) ? $restricted_dimensions : array());
		
		ajx_extra_data(array('parents' => $member_parents, 'genid' => array_var($_GET, 'genid')));
		
		$this->setTemplate('dim_properties');
	}
	
	
	
	function get_assignable_parents() {
		if(!can_manage_dimension_members(logged_user())) {
			flash_error(lang('no access permissions'));
			ajx_current("empty");
			return;
		}
		
		$dim_id = get_id('dim');
		$otype_id = get_id('otype');
		
		$parents_info = self::getAssignableParents($dim_id, $otype_id);
		
		ajx_extra_data(array("parents" => $parents_info));
		ajx_current("empty");
	}
	
	private function getAssignableParents($dim_id, $otype_id) {
		$parents = Members::instance()->findAll(array("conditions" => array("`object_type_id` IN (
			SELECT `parent_object_type_id` FROM `". DimensionObjectTypeHierarchies::instance()->getTableName() ."` WHERE `dimension_id` = ? AND `child_object_type_id` = ?
		)", $dim_id, $otype_id)));
		
		$parents_info = array();
		foreach ($parents as $parent) {
			$parents_info[] = array('id' => $parent->getId(), 'name' => $parent->getName());
		}
		
		$dim_obj_type = DimensionObjectTypes::instance()->findById(array('dimension_id' => $dim_id, 'object_type_id' => $otype_id));
		if ($dim_obj_type && $dim_obj_type->getIsRoot()) {
			array_unshift($parents_info, array('id' => 0, 'name' => lang('none')));
		}
		
		return $parents_info;
	}
	
	
	
	
	function edit_permissions() {
		if (!can_manage_security(logged_user())) {
			flash_error(lang('no access permissions'));
			ajx_current("empty");
			return;
		}
		
		$member = Members::instance()->findById(get_id());
		if (!$member instanceof Member) {
			flash_error(lang('member dnx'));
			ajx_current("empty");
			return;
		}
		
		if (!array_var($_POST, 'permissions')) {

			$permission_parameters = permission_member_form_parameters($member);
			tpl_assign('permission_parameters', $permission_parameters);

		} else {
			try {
				DB::beginWork();
				
				save_member_permissions($member);

				DB::commit();
				flash_success(lang('success user permissions updated'));
				ajx_current("back");
			} catch (Exception $e) {
				DB::rollback();
				flash_error($e->getMessage());
				ajx_current("empty");
			}
		}
	}
	
	
	function quick_add_form() {

		ajx_current("empty");
		$this->setLayout('empty');
		$dimension_id = array_var($_GET, 'dimension_id');
		$dimension = is_numeric($dimension_id) ? Dimensions::instance()->findById($dimension_id) : null;
		
		if ($dimension instanceof Dimension){

			$object_types = array();
			$parent_member_id = array_var($_GET, 'parent_member_id');
			
			$parent_member = Members::instance()->findById($parent_member_id);
			if ($parent_member instanceof Member) {
				$object_types = DimensionObjectTypes::getChildObjectTypes($parent_member);
				if(count($object_types) == 0){
					$parent_member = null;
					$object_types = DimensionObjectTypes::instance()->findAll(array("conditions"=>"enabled=1 AND dimension_id = $dimension_id AND is_root = 1 AND object_type_id<>(SELECT id from ".TABLE_PREFIX."object_types WHERE name='company')"));
				}				
			} else {
				$object_types = DimensionObjectTypes::instance()->findAll(array("conditions"=>"enabled=1 AND dimension_id = $dimension_id AND is_root = 1 AND object_type_id<>(SELECT id from ".TABLE_PREFIX."object_types WHERE name='company')"));
			}
			
			$obj_types = array();
			$editUrls = array();
			foreach ($object_types as $object_type ) {

				// Exclude member types of disabled plugins
				$ot = ObjectTypes::instance()->findById($object_type->getObjectTypeId());
				if (!$ot instanceof ObjectType) continue;
				if ($ot->getPluginId() > 0) {
					$plugin = Plugins::instance()->findById($ot->getPluginId());
					if (!$plugin instanceof Plugin) continue;
					if (!$plugin->isActive()) continue;
				}
				
				$options = $object_type->getOptions(1);
				if (isset($options->defaultAjax) && $options->defaultAjax->controller != "dashboard" )  {
					
					$editUrls[$object_type->getObjectTypeId()] = get_url( $options->defaultAjax->controller, 'add' );
					
				}else{
					
					$t = ObjectTypes::instance()->findById($object_type->getObjectTypeId());
					$obj_types[$t->getId()] = $t;
					
					$class_name = Env::getControllerClass($t->getName());
					$controller_exists = controller_exists($t->getName(), $t->getPluginId());
					if ($controller_exists) {
						Env::useController(ucfirst($t->getName()));
						eval('$controller = new '.$class_name.'();');
					}
					if ($t && controller_exists($t->getName(), $t->getPluginId()) && $t->getHandlerClass()!='' && $controller_exists && method_exists($controller, 'add')) {
						$params = array("type" => $t->getId());
						if ($parent_member instanceof Member) $params['parent'] = $parent_member->getId();
						
						$editUrls[$t->getId()] = get_url($t->getName(), 'add', $params);
					} else {
						$params = array("dim_id" => $dimension_id, "type" => $t->getId());
						if ($parent_member instanceof Member) $params['parent'] = $parent_member->getId();
						
						$editUrls[$t->getId()] = get_url('member', 'add' , $params);
					}
				}
			}
			
			$urls = array();
			foreach ($editUrls as $ot_id => $url) {
				$ot = array_var($obj_types, $ot_id);

				$can_create_object_type = true;
				Hook::fire('can_create_object_type', array('ot' => $ot), $can_create_object_type);
				
				if ($can_create_object_type) {
					if ($ot instanceof ObjectType) {
						$link_text = ucfirst(Members::getTypeNameToShowByObjectType($dimension_id, $ot->getId()));
						$iconcls = $ot->getIconClass();
					} else {
						$link_text = lang('new');
						$iconcls = "";
					}
					$urls[] = array('link_text' => $link_text, 'url' => $url, 'iconcls' => $iconcls);
				}
			}
			
			Hook::fire('member_quick_add_urls', array('dimension' => $dimension, 'object_types' => $object_types, 'parent_member' => $parent_member), $urls);
			
			if (count($urls) > 1) {
				ajx_extra_data(array('draw_menu' => 1, 'urls' => $urls));
			} else {
				ajx_extra_data(array('urls' => $urls));
			}
			
		} else {
			Logger::log("Invalid dimension: $dimension_id");
		}
		
	}
	
	
	/**
	 * After drag and drop
	 */
	function add_default_permissions() {
		ajx_current("empty");
		
		$mem_id = array_var($_REQUEST, 'member_id');
		$user_ids = explode(',', array_var($_REQUEST, 'user_ids'));
		foreach ($user_ids as $k => &$uid) if (!is_numeric($uid)) unset($user_ids[$k]);
		
		if (can_manage_security(logged_user()) && is_numeric($mem_id)) {
			$member = Members::instance()->findById($mem_id);
			$users = Contacts::instance()->findAll(array('conditions' => 'id IN ('.implode(',', $user_ids).')'));
			
			if ($member instanceof Member &&  is_array($users) && count($users) > 0) {
				$permissions_decoded = array();
				foreach ($users as $user) {
					$role_perms = RoleObjectTypePermissions::instance()->findAll(array('conditions' => array("role_id=?", $user->getUserType())));
					foreach ($role_perms as $role_perm) {
						$pg_obj = new stdClass();
						$pg_obj->pg = $user->getPermissionGroupId();
						$pg_obj->o = $role_perm->getObjectTypeId();
						$pg_obj->d = $role_perm->getCanDelete();
						$pg_obj->w = $role_perm->getCanWrite();
						$pg_obj->r = 1;
						$permissions_decoded[] = $pg_obj;
					}
				}
				$permissions = json_encode($permissions_decoded);
				
				Env::useHelper('permissions');
				try {
					DB::beginWork();
					
					save_member_permissions_background(logged_user(), $member, $permissions);
					
					DB::commit();
				} catch (Exception $e) {
					DB::rollback();
					flash_error($e->getMessage());
				}
			}
		}
	}
	
	/**
	 * Used for Drag & Drop, adds objects to a member
	 * @author alvaro
	 */
	function add_objects_to_member() {
		$ids = json_decode(array_var($_POST, 'objects'));
		$mem_id = array_var($_POST, 'member');
		$reclassify_in_associations = array_var($_POST, 'reclassify_in_associations');
		
		if (!is_array($ids) || count($ids) == 0) {
			ajx_current("empty");
			return;
		}
		$is_multiple = false;
		if (count($ids) > 1){
		    $is_multiple = true;
		}
		
		try {
			DB::beginWork();
		  if ($mem_id) {
		  	
		  	$user_ids = array();
			$member = Members::instance()->findById($mem_id);
			
			$objects = array();
			$prev_classification = array();
			$from = array();
			foreach ($ids as $oid) {
				/* @var $obj ContentDataObject */
				$obj = Objects::findObject($oid);

				// invoiced time entries and actual expenses must keep the classification they were invoiced with
				if ($obj instanceof ContentDataObject && ($invoiced_error = $obj->getInvoicedReclassifyError())) {
					throw new Exception($invoiced_error);
				}

				if ($obj instanceof ContentDataObject && $obj->canEdit(logged_user()) && $obj->canAddToMember(logged_user(), $member, active_context())) {
					// to use when saving the application log
					$old_content_object = $obj->generateOldContentObjectData();
					
					$prev_classification[$obj->getId()] = $obj->getMemberIds();
					
					$null = null;
					Hook::fire('before_classify_additional_verifications', array('object' => $obj, 'member_ids' => array($member->getId())), $null);
					
					
					if (in_array($obj->getObjectTypeName(), array('timeslot', 'payment_receipt'))) {
						
						// get the current members of the object with different member type than the new member
						$memArray = ObjectMembers::getMemberIdsByObject($obj->getId(), [$member->getObjectTypeId()]);
						// add the new member to the array
						$memArray[] = $member->getId();
						// after having all the new members of the object, check if the members match with the task
						$result = $obj->validateObjMembersWithObjectRelatedMembers($memArray,true);
				
						if (!$result['projectIdsMatch'] || !$result['clientIdsMatch'] || !$result['jobPhaseIdsMatch']) {
			
							$errorMessage = $obj->validateObjMembersWithObjectRelatedMembersBuildErrorMessage($result);
							//throw new Exception($errorMessage);

							// after asking the user if they want to remove the task from the timeslot/expense
							// if the user answers yes, remove it
							if (array_var($_REQUEST, 'remove_obj_task')) {
								// if the object is a timeslot, remove the task from the timeslot
								if ($obj instanceof Timeslot) {
									$task = $obj->getRelObject();
									$obj->setRelObjectId(0);
									$obj->save();
								} 
								// if the object is an expense, remove the task from the expense
								else if (class_exists('PaymentReceipt') && $obj instanceof PaymentReceipt) {
									$task = $obj->getTask();
									$obj->setTaskId(0);
									$obj->save();
								}
								
								// call the save function of the task to trigger the needed recalculations
								if ($task instanceof ProjectTask) {
									$task->save();
								}
								
							} else {
								// ask the user if they want to remove the task so we can continue with reclassification
								$ot = ObjectTypes::instance()->findById($obj->getObjectTypeId());
								evt_add("dragdrop ask to remove task", [
									"message" => lang('Your are re-classifying obj-type X into another project. This will remove the current task associated to them.', strtolower($ot->getPluralObjectTypeName())),
									"question" => lang('do you want to proceed'),
									"ids" => $ids,
									"member_id" => $mem_id,
									"reclassify_in_associations" => $reclassify_in_associations,
									"remove_prev" => array_var($_REQUEST, 'remove_prev'),
								]);
								
								// return an empty response
								ajx_current("empty");
								// rollback the database transaction
								DB::rollback();
								// exit the function
								return;
							}
						}
					}


					$dim_obj_type_content = DimensionObjectTypeContents::instance()->findOne(array('conditions' => array('`dimension_id`=? AND `dimension_object_type_id`=? AND `content_object_type_id`=?', $member->getDimensionId(), $member->getObjectTypeId(), $obj->getObjectTypeId())));
					if (!($dim_obj_type_content instanceof DimensionObjectTypeContent)) continue;
					if (!$dim_obj_type_content->getIsMultiple() || array_var($_POST, 'remove_prev')) {
						$db_res = DB::execute("SELECT group_concat(om.member_id) as old_members FROM ".TABLE_PREFIX."object_members om INNER JOIN ".TABLE_PREFIX."members m ON om.member_id=m.id WHERE m.dimension_id=".$member->getDimensionId()." AND om.object_id=".$obj->getId());
						$row = $db_res->fetchRow();
						if (array_var($row, 'old_members') != "") $from[$obj->getId()] = $row['old_members'];
						// remove from previous members
						ObjectMembers::instance()->delete('`object_id` = ' . $obj->getId() . ' AND `member_id` IN (SELECT `m`.`id` FROM `'.TABLE_PREFIX.'members` `m` WHERE `m`.`dimension_id` = '.$member->getDimensionId().')');
					}
					
					$obj->addToMembers(array($member), null, $is_multiple, true);
					$obj->addToRelatedMembers(array($member), false, $reclassify_in_associations);
					$obj->override_workflow_permissions = true; // they are already verified before classification
					$obj->save();
					
					$obj->addToSharingTable();
					$objects[] = $obj;					
									
					if (Plugins::instance()->isActivePlugin('mail') && $obj instanceof MailContent) {
						$mc = new MailController();
						$conversation = MailContents::getMailsFromConversation($obj);
						foreach ($conversation as $conv_email) {
							if (array_var($_POST, 'attachment') && $conv_email->getHasAttachments()) {
								$conv_email_content = $conv_email->getContent();
								MailUtilities::parseMail($conv_email_content, $decoded, $parsedEmail, $warnings);
								$classification_data = array();
								for ($j=0; $j < count(array_var($parsedEmail, "Attachments", array())); $j++) {
									$classification_data["att_".$j] = true;
								}
								$mc->classifyFile($classification_data, $conv_email, $parsedEmail, array($member), array_var($_POST, 'remove_prev'), false);
							}
						}
					}

					// if object is a task, then apply classification to subtasks
					if ($obj instanceof ProjectTask) {

						// apply the same logic used in tasks controller to override subtasks classification.
						// The whole classification of the task in the dimension it was just classified
						// in is applied, not only the member added, so a dimension accepting several
						// members does not leave the subtasks with just the last one
						$changed_dimension_ids = array($member->getDimensionId());

						$member_ids = array();
						foreach ($obj->getMembers() as $obj_member) {
							if (in_array($obj_member->getDimensionId(), $changed_dimension_ids)) {
								$member_ids[] = $obj_member->getId();
							}
						}
						Hook::fire('modify_subtasks_member_ids', array('task' => $obj, 'parent' => $obj->getParent()), $member_ids);
	                  	$members_for_subtasks = count($member_ids) > 0
	                  		? Members::instance()->findAll(array('conditions' => "id IN (" . implode(',', $member_ids) . ")"))
	                  		: array();

						$obj->apply_members_to_subtasks($members_for_subtasks, true, $changed_dimension_ids);

						// apply the classification changes to related time entries and expenses
						$obj->override_related_objects_classification();

					}
					
					// if object is contact ask to add default permissions in member
					if ($obj instanceof Contact && $obj->isUser() && can_manage_security(logged_user())) {
						$user_ids[] = $obj->getId();
					}
				} else {
					$err_message = lang('you dont have permissions to classify object in member', $obj->getName(), $member->getName());
					if ($obj instanceof Timeslot) {
						$err_message = Timeslot::getCantEditMessage($err_message);
					}
					throw new Exception($err_message);
				}
			}
			
			// if object is contact ask to add default permissions in member
			if (can_manage_security(logged_user()) && count($user_ids) > 0 && $member->getDimension()->getDefinesPermissions()) {
				evt_add('ask to assign default permissions', array('user_ids' => $user_ids, 'member' => array('id' => $member->getId(), 'name' => clean($member->getName())), ''));
			}
			
			Hook::fire('after_dragdrop_classify', array('objects' => $objects, 'prev_classification' => $prev_classification), $member);
			
			$display_name = $member->getName();
			$lang_key = count($ids)>1 ? 'objects moved to member success' : 'object moved to member success';
			$log_datas = array();
			$actions = array();
			
			// add to application logs
			foreach ($objects as $obj) {
				$actions[$obj->getId()] = array_var($from, $obj->getId()) ? ApplicationLogs::ACTION_MOVE : ApplicationLogs::ACTION_COPY;
				$log_datas[$obj->getId()] = (array_var($from, $obj->getId()) ? "from:" . array_var($from, $obj->getId()) . ";" : "") . "to:" . $member->getId();
			}
			
			
			
		  } else {
			if ($dim_id = array_var($_POST, 'dimension')) {
				$dimension = Dimensions::getDimensionById($dim_id);
				$from = array();
				foreach ($ids as $oid) {
					/* @var $obj ContentDataObject */
					$obj = Objects::findObject($oid);
					if ($obj instanceof ContentDataObject) {
						// invoiced time entries and actual expenses must keep the classification they were invoiced with
						if ($invoiced_error = $obj->getInvoicedReclassifyError()) {
							throw new Exception($invoiced_error);
						}

						// to use when saving the application log
						$old_content_object = $obj->generateOldContentObjectData();
						
						$db_res = DB::execute("SELECT group_concat(om.member_id) as old_members FROM ".TABLE_PREFIX."object_members om INNER JOIN ".TABLE_PREFIX."members m ON om.member_id=m.id WHERE m.dimension_id=".$dim_id." AND om.object_id=".$obj->getId());
						$row = $db_res->fetchRow();
						if (array_var($row, 'old_members') != "") $from[$obj->getId()] = $row['old_members'];

						// let plugins reject clearing a whole dimension off an object - the classify branch
						// above has before_classify_additional_verifications for this, this branch had nothing.
						// Fired before the delete below (not just before addToMembers()), so a plugin checking
						// the object's current members still sees them - once the delete runs, the dimension
						// already looks empty and there would be nothing left to protect.
						$declassify_null = null;
						Hook::fire('before_declassify_additional_verifications', array('object' => $obj, 'dimension_id' => $dim_id), $declassify_null);

						// remove from previous members
						ObjectMembers::instance()->delete('`object_id` = ' . $obj->getId() . ' AND `member_id` IN (
							SELECT `m`.`id` FROM `'.TABLE_PREFIX.'members` `m` WHERE `m`.`dimension_id` = '.$dim_id.')');

						$obj->addToMembers(array());
						$obj->addToSharingTable();
						$objects[] = $obj;
					}
				}
				
				$display_name = $dimension->getName();
				$lang_key = count($ids)>1 ? 'objects removed from' : 'object removed from';
				$log_datas = array();
				$actions = array();
				
				// add to application logs
				foreach ($objects as $obj) {
					$actions[$obj->getId()] = array_var($from, $obj->getId()) ? ApplicationLogs::ACTION_MOVE : ApplicationLogs::ACTION_COPY;
					$log_datas[$obj->getId()] = (array_var($from, $obj->getId()) ? "from:" . array_var($from, $obj->getId()) . ";" : "");
				}
			}
		  }
		  
		  DB::commit();
		  
		  foreach ($objects as $object) {
		  	ApplicationLogs::instance()->createLog($object, $actions[$object->getId()], false, true, true, $log_datas[$object->getId()]);
		  }
		  
		  flash_success(lang($lang_key, $display_name));
		  if (array_var($_POST, 'reload')) ajx_current('reload');
		  else ajx_current('empty');
		
		} catch (Exception $e) {
			DB::rollback();
			ajx_current("empty");
			flash_error($e->getMessage());
		}
	}
	

	
	function archive() {
		if (!can_manage_dimension_members(logged_user())) {
			flash_error(lang('no access permissions'));
			ajx_current("empty");
			return;
		}
		$member = Members::instance()->findById(get_id());
		if (!$member instanceof Member) {
			flash_error(lang('member dnx'));
			ajx_current("empty");
			return;
		}
		if (get_id('user')) $user = Contacts::instance()->findById($get_id('user'));
		else $user = logged_user();
		
		if (!$user instanceof Contact) {
			ajx_current("empty");
			return;
		}
		
		try {
			DB::beginWork();
			set_time_limit(0);
			
			$count = $member->archive($user);
			
			evt_add("reload dimension tree", array('dim_id' => $member->getDimensionId()));
			if (array_var($_REQUEST, 'dont_back')) ajx_current("empty");
			else ajx_current("back");
			DB::commit();
			ApplicationLogs::createLog($member,ApplicationLogs::ACTION_ARCHIVE);
		} catch (Exception $e) {
			DB::rollback();
			flash_error($e->getMessage());
			ajx_current("empty");
		}
	}
	
	
	function unarchive() {
		if (!can_manage_dimension_members(logged_user())) {
			flash_error(lang('no access permissions'));
			ajx_current("empty");
			return;
		}
		$member = Members::instance()->findById(get_id());
		if (!$member instanceof Member) {
			flash_error(lang('member dnx'));
			ajx_current("empty");
			return;
		}
		if (get_id('user')) $user = Contacts::instance()->findById(get_id('user'));
		else $user = logged_user();
		
		if (!$user instanceof Contact) {
			ajx_current("empty");
			return;
		}
		
		try {
			DB::beginWork();
			set_time_limit(0);
			
			$count = $member->unarchive($user);
			
			evt_add("reload dimension tree", array('dim_id' => $member->getDimensionId()));
			
			if (array_var($_REQUEST, 'dont_back')) ajx_current("empty");
			else ajx_current("back");
			flash_success(lang('success unarchive member', $member->getName(), $count));
			DB::commit();
			ApplicationLogs::createLog($member, ApplicationLogs::ACTION_UNARCHIVE);
		} catch (Exception $e) {
			DB::rollback();
			flash_error($e->getMessage());
			ajx_current("empty");
		}
	}


	/**
	 * Unarchive multiple members.
	 *
	 * This function will unarchive the given members and return an array with the
	 * number of successful unarchives and the number of errors encountered.
	 *
	 * @param array $member_ids Array of member IDs to unarchive.
	 * @param Contact|null $user User performing the unarchive action, defaults to logged user.
	 *
	 * @return array An array with 2 elements: [0] is the number of successful unarchives,
	 *               and [1] is the number of errors encountered.
	 */
	function unarchive_multiple($member_ids, $user = null) {
		$succ = 0;
		$err = 0;

		if (is_null($user)) $user = logged_user();
		
		// Ensure the user is a valid contact
		if (!$user instanceof Contact) {
			ajx_current("empty");
			return;
		}
		
		// Filter out non-numeric member IDs
		$member_ids = array_filter($member_ids, 'is_numeric');
		if (count($member_ids) == 0) {
			ajx_current("empty");
			return;
		}
		
		// Retrieve members based on filtered IDs
		$members = Members::instance()->findAll(array('conditions' => 'id IN (' . implode(',', $member_ids) . ')'));
		if (count($members) == 0) {
			ajx_current("empty");
			return;
		}
		
		try {
			DB::beginWork();
			set_time_limit(0);
			$dimension_ids = array();
			// Unarchive each member
			foreach ($members as $member) {
				$member->unarchive($user);
				$dimension_ids[] = $member->getDimensionId();
				$succ++;
			}
			
			DB::commit();
			flash_success(lang('success unarchive members', count($members)));

			$dimension_ids = array_unique(array_filter($dimension_ids));
			foreach ($dimension_ids as $dim_id) {
				evt_add("reload dimension tree", array('dim_id' => $dim_id));
			}
			
		} catch (Exception $e) {
			$err++;
			DB::rollback();
			flash_error($e->getMessage());
			ajx_current("empty");
		}
		
		return [$succ, $err];
	}
	
	// get member selectors for add to the view 
	function get_rendered_member_selectors() {
		$object_members = array();
		$objectId = 0;
		if(get_id()){
			$object = Objects::findObject(get_id());
			$object_type_id = $object->manager()->getObjectTypeId();
			$object_members = $object->getMemberIds();
			$objectId = get_id();
		}else{
			$object_type_id = array_var($_GET, 'objtypeid');
			if(array_var($_GET,'members')){
				$object_members = explode(',', array_var($_GET,'members'));	
			}			
		}
		
		if(count($object_members) == 0){
			$object_members = active_context_members(false);
		}
		
		$genid = array_var($_GET, 'genid');
		$listeners = array();
	
		//ob_start — Turn on output buffering
		//no output is sent from the script (other than headers), instead the output is stored in an internal buffer.
		ob_start();
		//get skipped dimensions for this view
		$view_name = array_var($_GET, 'view_name');
		$dimensions_to_show = explode(",",user_config_option($view_name."_view_dimensions_combos"));
		$dimensions_to_skip = array_diff(get_user_dimensions_ids(), $dimensions_to_show);
		
		render_member_selectors($object_type_id, $genid, $object_members, array('listeners' => $listeners),$dimensions_to_skip,null,false);
	
		ajx_current("empty");
	
		//Gets the current buffer contents and delete current output buffer.
		//ob_get_clean() essentially executes both ob_get_contents() and ob_end_clean().
		ajx_extra_data(array("htmlToAdd" => ob_get_clean()));
		ajx_extra_data(array("objectId" => $objectId));
		
	
	} // get_rendered_member_selectors
	
	
	
	
	function save_permission_group() {
		ajx_current("empty");
		if (!can_manage_dimension_members(logged_user())) {
			flash_error(lang('no access permissions'));
			return;
		}
		$member = Members::instance()->findById(array_var($_REQUEST, 'member_id'));
		if (!$member instanceof Member) {
			flash_error(lang('member dnx'));
			return;
		}
		
		$members = array($member);
		
		// if apply to submembers is checked get submembers verifying logged user permissions
		if (array_var($_REQUEST, 'apply_submembers') > 0) {
			$dimension = $member->getDimension();
			$pg_ids_str = implode(',', logged_user()->getPermissionGroupIds());
			
			$extra_conditions = "";
			if (!logged_user()->isAdministrator() && !$dimension->hasAllowAllForContact($pg_ids_str)) {
				$extra_conditions = " AND EXISTS (SELECT cmp.member_id FROM ".TABLE_PREFIX."contact_member_permissions cmp
					WHERE cmp.member_id=".TABLE_PREFIX."members.id AND cmp.permission_group_id IN (". $pg_ids_str .")
					AND cmp.object_type_id IN (".ContactMemberPermissions::accessGrantingObjectTypesSubquery()."))";
			}
			$childs = $member->getAllChildren(true, null, $extra_conditions);
			$members = array_merge($members, $childs);
		}
		
		$pg_id = array_var($_REQUEST, 'pg_id');
		$permissions = array_var($_REQUEST, 'perms');
		
		$all_permissions = array();
		foreach ($members as $member) {
			$all_permissions[$member->getId()] = json_decode($permissions);
			foreach ($all_permissions[$member->getId()] as &$perm) {
				$perm->m = $member->getId();
			}
		}
		$all_permissions_str = json_encode(array_flat($all_permissions));
		$_POST['permissions'] = $all_permissions_str;
		
		try {
			DB::beginWork();
			
			$_POST['root_perm_genid'] = 'dummy_root_perm_genid';
			save_user_permissions_background(logged_user(), $pg_id, false, array(), true);
			
			$null = null;
			Hook::fire('after_save_member_permissions_for_pg', $_REQUEST, $null);
			
			DB::commit();
			flash_success(lang("permissions successfully saved"));
			
		} catch (Exception $e) {
			DB::rollback();
			flash_error($e->getMessage());
		}
	}

    function get_contacts_of_member(){
        ajx_current("empty");
        
        $response = null;
		$client_billing_address = null;
        $member_ids = explode(',', array_var($_REQUEST, 'customer_id', ''));
        $invoice_id = array_var($_REQUEST, 'invoice_id');
        
        foreach ($member_ids as $member_id) {
	        $member = Members::instance()->findById($member_id);
	        $member_data = $this->getContactsOfMember($member, array_var($_REQUEST, 'company_data'), $invoice_id);
	        
	        if (is_null($response)) {
	        	$response = $member_data;
	        } else {
				// don't override previous key 'Company'
	        	if (!isset($response['contacts']['Company']) && isset($member_data['contacts']['Company']) && count($member_data['contacts']['Company']) > 0) {
	        		
					$response['contacts']['Company'] = array_merge($response['contacts']['Company'], $member_data['contacts']['Company']);
					
					// set this var only if we have a new value
					$ba = $response['contacts']['Company'][0]['billing_address'];
					if (isset($ba) && is_array($ba) && count($ba) > 0) {
						$client_billing_address = $ba;
					}
	        	}

	        	if (isset($member_data['contacts']['Billing Company']) && count($member_data['contacts']['Billing Company']) > 0) {
					if (!isset($response['contacts']['Billing Company'])) $response['contacts']['Billing Company'] = [];
	        		$response['contacts']['Billing Company'] = array_merge($response['contacts']['Billing Company'], $member_data['contacts']['Billing Company']);
	        	}

				if (count($member_data['contacts']) > 0) {

	        		$response['custom_properties'] = array_merge($response['custom_properties'], $member_data['custom_properties']);
					
					// don't override previous contacts found with same key
					foreach ($member_data['contacts'] as $k => $c) {
						if (!isset($response['contacts'][$k])) {
							$response['contacts'][$k] = $c;
						}
					}
	        	}
	        }
        }
        
		//best solution will be get all address
		//$response['contacts']['Company'][0]['client billing address']=$client_billing_address;

		//fix patch if billing address is null (not have billing in project), override with CLIENT billing address
		if(isset($client_billing_address) && isset($response['contacts']['Company'][0]['billing_address'][0]['parsed']) && $response['contacts']['Company'][0]['billing_address'][0]['parsed']=='')
		{
			$response['contacts']['Company'][0]['billing_address']=$client_billing_address;
		}
		
        ajx_extra_data(array('response' => $response));
    }
    
    static function getContactsOfMember($member,$need_company_data,$invoice_id = null){
    	// prevent errors when no member is given
    	if (!$member instanceof Member) {
    		return array();
    	}
        $cp_contacts = self::getCPContactsOfMember($member);
        ksort($cp_contacts['contacts']);
        if($need_company_data && Plugins::instance()->isActivePlugin('income')){
        	$customer_data = InvoiceController::customerDataLogic($member->getId(),$invoice_id);
        	if ($customer_data) {
				$client_key = $customer_data['is_billing_client'] ? "Billing Company" : "Company";
            	$cp_contacts['contacts'][$client_key][] = array_merge(['name'=>$member->getName()], $customer_data);
        	}
        }
        return $cp_contacts;
    }

    static function getCPContactsOfMember(Member $member){
        
        $return =['custom_properties'=>[],'contacts'=>[]];
        if(!is_null($member)){
        	
        	$mem_ot_name = '';
        	$ot = ObjectTypes::instance()->findById($member->getObjectTypeId());
        	if ($ot) $mem_ot_name = $ot->getObjectTypeName();
        	
            /** @var CustomProperty $cp */
            //ask if we have billing contact property
        	$cps = array_filter(CustomProperties::getAllCustomPropertiesByObjectType($member->getObjectTypeId()),function($cp){
                return $cp->getType()=='contact';
            });
            foreach($cps as $cp){
                /** @var CustomProperty $cp */
            	$cp_values = CustomPropertyValues::getCustomPropertyValues($member->getObjectId(), $cp->getId());
            	if (!$cp_values) continue;
            	foreach ($cp_values as $cp_value) {
                    $contact = Contacts::instance()->findById($cp_value->getValue());
                    if ($contact instanceof Contact) {
                    	$contact_info = $contact->getArrayInfo();
                    	$contact_info['code'] = $cp->getCode();
                    	$return['contacts'][trim($mem_ot_name." ".$cp->getName())][] = $contact_info;
                    }
                }
                $return['custom_properties'][] = $cp->getArrayInfo();
            }
            
            return $return;
        }else{
            return false;
        }
    }

    function get_by_id(){
        ajx_current("empty");
        ajx_extra_data(['response'=>Members::instance()->findById(array_var($_REQUEST, 'customer_id'))->getArrayInfo()]);
    }


	static function api_show_member_by_id($id) {
		return Members::getMemberById($id);
	}
}