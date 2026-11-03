<script>

og.eventManager.addListener('template object added',function(data){
	if (data.object) {
		og.redrawTemplateObjectsLists(data.object);
	}
});

og.eventManager.addListener('ask user to fix template repetitive tasks', function(data){
	if (data.template_id && data.tasks) {
		og.askUserToFixRepetitiveTemplateTasks(data);
	}
});

og.eventManager.addListener('reload member restrictions', 
 	function (genid){ 
		App.modules.addMemberForm.drawDimensionRestrictions(genid, document.getElementById(genid + 'dimension_id').value);
 	}
);

og.eventManager.addListener('current panel back',
	function () {
		var currentPanel = Ext.getCmp('tabs-panel').getActiveTab();
		if (currentPanel) {
			currentPanel.back();
		}
	}
);

og.eventManager.addListener('reload current panel',
	function () {
		// A pending operation fired earlier in this same response (e.g. the auto
		// reclassification that runs after a member association changes) may schedule
		// its own panel reload with up-to-date data. When that happens, skip this
		// immediate reload to avoid reloading the panel two (or more) times.
		if (og.suppressNextCurrentPanelReload) {
			og.suppressNextCurrentPanelReload = false;
			return;
		}
		var currentPanel = Ext.getCmp('tabs-panel').getActiveTab();
		if (currentPanel) {
			currentPanel.reload();
		}
	}
);
og.eventManager.addListener('reload tab panel', 
 	function (name){
 		if (name) {
			var el = Ext.getCmp(name);
			if (el) el.reset();
  		}
 	}
);

og.eventManager.addListener('reload user picture', 
 	function (data){
 		$("#"+data.el_id).attr('src', data.url);
 		if (data.file_id && data.hf_picture) {
 			$("#"+data.hf_picture).val(data.file_id);
 		}
 	}
);

og.eventManager.addListener('reload member properties', 
 	function (genid){
 		App.modules.addMemberForm.drawDimensionProperties(genid, document.getElementById(genid + 'dimension_id').value);
 	}
);

og.eventManager.addListener('update dimension tree node',
		function (data){
			var tree = Ext.getCmp("dimension-panel-" + data.dim_id);
			if (tree && !tree.hidden){

				var callback_extra_params = {
					dim_id:data.dim_id,
					select_node: data.select_node,
					member_id:data.member_id,
					expand_parent: data.expand_parent
				};
				og.getMemberFromServer(data.member_id, og.updateDimensionTreeNode, callback_extra_params);					
			}
		}
);

og.eventManager.addListener('reload dimension tree',
	function (data){
		var tree = Ext.getCmp("dimension-panel-" + data.dim_id);
		if (tree && !tree.hidden){
			if (!og.reloadingDimensions){
				og.reloadingDimensions = {};
			}
			if (!og.reloadingDimensions[data.dim_id]){
				og.reloadingDimensions[data.dim_id] = true;
				setTimeout(function(){
					og.reloadingDimensions[data.dim_id] = false;
				}, 1000);
								
				if (tree) {
					var selection = tree.getSelectionModel().getSelectedNode();
					var selection_id = selection ? selection.id : null;
	
					tree.suspendEvents();
					var expanded = [];
					tree.root.cascade(function(){
						if (this.isExpanded()) expanded.push(this.id);
					});
					tree.loader.load(tree.getRootNode(), function() {
						og.reloadingDimensions[data.dim_id] = false;
						tree.expanded_once = false;
						
						// If the previously selected node was deleted, it won't exist after reload.
						// In that case, don't restore expanded state based on stale selection.
						if (selection_id && !tree.getNodeById(selection_id)) {
							selection_id = null;
							expanded = [];
						}
						
						og.expandCollapseDimensionTree(tree, expanded, selection_id);
						
						// If a target node is provided (e.g. deleted member's parent), expand/select it using the tree logic.
						// This will fetch parents from server if needed, ensuring correct expansion.
						if (data && data.node) {
							setTimeout(function(){
								og.memberTreeExternalClick(tree.dimensionCode, data.node);
							}, 200);
						} else if (selection_id) {
							setTimeout(function(){
								// selection_id exists in the reloaded tree, safe to re-select
								og.memberTreeExternalClick(tree.dimensionCode, selection_id);
							}, 200);
						} else {
							// If no valid selection remains (e.g. deleted), fall back to root context
							try { tree.selectRoot(); } catch (e) {}
							try { tree.getRootNode().expand(false, false); } catch (e) {}
							og.contextManager.cleanActiveMembers(data.dim_id);
						}
					});
					tree.resumeEvents();
				}
			}
		}
	}
);

og.eventManager.addListener('reset dimension tree', 
 	function (dim_id){
 		if (!og.reloadingDimensions){ 
 			og.reloadingDimensions = {} ;
 		}
 		if (!og.reloadingDimensions[dim_id]){
	 		og.reloadingDimensions[dim_id] = true ;
	 		var tree = Ext.getCmp("dimension-panel-" + dim_id);
	 		if (tree) {
		 		tree.suspendEvents();
 				tree.loader = tree.initialLoader;
		 		tree.loader.load(tree.getRootNode(),function(){
			 		tree.resumeEvents(); 
			 		og.Breadcrumbs.refresh(tree.getRootNode());
			 	});
		 		tree.expandAll();
	 		}
 		}
 	}
);

og.eventManager.addListener('external dimension member click', 
		function (data){
			var tree = Ext.getCmp("dimension-panel-" + data.dim_id);
			og.memberTreeExternalClick(tree.dimensionCode, data.member_id);
		}
);

og.eventManager.addListener('select dimension member', 
	function (data){
		if (og.reloadingDimensions[data.dim_id]) {
		//	og.select_member_after_reload = data;
		} else {
			og.selectDimensionTreeMember(data);
		}
	}
);

og.eventManager.addListener('company added', 
 	function (company) {
 		var elems = document.getElementsByName("contact[company_id]");
 		for (var i=0; i < elems.length; i++) {
 			if (elems[i].tagName == 'SELECT') {
	 			var opt = document.createElement('option');
	        	opt.value = company.id;
		        opt.innerHTML = company.name;
	 			elems[i].appendChild(opt);
 			}
 		}
 	}
);

og.eventManager.addListener('contact added from mail', 
	function (obj) {
		var hf_contacts = document.getElementById(obj.hf_contacts);
		if (hf_contacts) hf_contacts.value += (hf_contacts != '' ? "," : "") + obj.combo_val;
		var div = Ext.get(obj.div_id);
 		if (div) div.remove();
 	}
);

og.eventManager.addListener('draft mail autosaved', 
	function (obj) {
		var hf_id = document.getElementById(obj.hf_id);
		if (hf_id) hf_id.value = obj.id;
 	}
);

og.eventManager.addListener('popup',
	function (args) {
		og.msg(args.title, args.message, args.timeout | 0, args.type, args.sound);
	}
);

og.eventManager.addListener('user preference changed',
	function(option) {
		switch (option.name) {
			case 'localization':
				window.location.reload();
				break;
			case 'members_per_page':
				og.preferences[option.name] = option.value;
				og.config['members_per_page'] = parseInt(option.value, 10) || og.config['files_per_page'];
				break;
			default:
				og.preferences[option.name] = option.value;
				break;
		}
	}
);

og.eventManager.addListener('download document',
	function(args) {
		if(args.reloadDocs){
			//og.openLink(og.getUrl('files', 'list_files'));
			og.panels.documents.reload();
		}	
		location.href = og.getUrl('files', 'download_file', {id: args.id, validate:0});
	}
);

og.eventManager.addListener('config option changed',
	function(option) {
		og.config[option.name] = option.value;
	}
);

og.eventManager.addListener('tabs changed',
	function(option) {
		window.location.href = '<?php echo ROOT_URL?>';
	}
);
og.eventManager.addListener('logo changed',
	function(option) {
		if (og.ownerCompany.id == option.id) {
			window.location.href = '<?php echo ROOT_URL?>';
		}
	}
);
og.eventManager.addListener('expand menu panel',
	function(options) {
		og.expandMenuPanel(options);
	}
);

og.eventManager.addListener('after member save', 
	function (member){
		//add member to og.dimension
		og.addMemberToOgDimensions(member.dimension_id,member);		
		
	}
);

og.eventManager.addListener('try to select member',
	function (member) {
		if (og.resettingAllTrees) return;

		var milis = 1000;
		if (member.timeout_milis) milis = member.timeout_milis;
		
		if (!og.try_to_select_member_intervals) og.try_to_select_member_intervals = {};
		
		var interval = setInterval(function(){
			var tree = Ext.getCmp("dimension-panel-" + member.dimension_id);
			var treenode = tree ? (member.id > 0 ? tree.getNodeById(member.id) : tree.getRootNode()) : null;
			if (treenode) {
				treenode.fireEvent('click', treenode);
				og.Breadcrumbs.refresh(treenode);
				let interval = og.try_to_select_member_intervals[treenode.id];
				clearInterval(interval);
			}
		}, milis);
		og.try_to_select_member_intervals[member.id] = interval;
	}
);

og.eventManager.addListener('try to expand member',
	function (member) {
		var interval = setInterval(function(){
			var tree = Ext.getCmp("dimension-panel-" + member.dimension_id);
			var treenode = tree ? tree.getNodeById(member.id) : null;
			if (treenode) {
				treenode.expand();
				clearInterval(interval);
			}
		}, 600);
	}
);


og.eventManager.addListener('select member after add',
	function (member){
		if (og.preferences.access_member_after_add) {
			var tree = Ext.getCmp("dimension-panel-" + member.dimension_id);
			if (tree) {
				setTimeout(function () {
					if (member.parent_id > 0) {
						og.eventManager.fireEvent('try to expand member', {id:member.parent_id, dimension_id:member.dimension_id});
					}
					og.eventManager.fireEvent('try to select member', member);
				}, 1000);
			}
		}
	}
);

og.eventManager.addListener('ask to select member',
	function (member){
		
			if (og.preferences.access_member_after_add_remember == '1') {
	
				if (og.preferences.access_member_after_add) {
					var tree = Ext.getCmp("dimension-panel-" + member.dimension_id);
					if (tree) {
						setTimeout(function () {
							var treenode = tree.getNodeById(member.id);
							if (treenode) {
								treenode.fireEvent('click', treenode);
							} else {
								og.eventManager.fireEvent('try to select member', member);
							}
						}, 500);
					}
				}
				
			} else {
	
				var selected_member_name = member.sel_mem != '' ? member.sel_mem : lang('general view');
				
				var old_yes_text = Ext.MessageBox.buttonText.yes;
				var old_no_text = Ext.MessageBox.buttonText.no;
				Ext.MessageBox.buttonText.yes = lang('access member', '<span class="bold">'+ member.name +'</span>');
				Ext.MessageBox.buttonText.no = lang('stay at', '<span class="bold">'+ selected_member_name +'</span>');
	
				var html = lang('new member added popup msg', '<span class="bold">' + member.type + '</span>', '<span class="bold">' + member.name + '</span>') + '<br />';
				html += lang('what would you like to do next') + '<br /><br />';
				html += '<input type="checkbox" name="remember_after_member_add" id="remember_after_member_add">&nbsp;';
				html += '<label for="remember_after_member_add" style="cursor:pointer;display:inline;font-weight:normal;font-size:100%;margin:0;">' + 
					lang('remember my choice and do not ask again in the future') + '</label><br />';
				html += '<span class="bold">'+ lang('message') +': </span>' + lang('this user option can be changed');
	
				Ext.Msg.show({
					title: lang('new member added popup title', member.type, member.name),
					msg: html,
					buttons: Ext.Msg.YESNO,
					fn: function(button, text){
	
						if (button == 'yes') {
							var tree = Ext.getCmp("dimension-panel-" + member.dimension_id);
							if (tree) {
								var treenode = tree.getNodeById(member.id);
								if (treenode) {
									treenode.fireEvent('click', treenode);
								} else {
									og.eventManager.fireEvent('try to select member', member);
								}
							}
						}
					
						var remember = document.getElementById("remember_after_member_add").checked;
						if (remember) {
							og.openLink(og.getUrl('account', 'update_user_preference', {name:'access_member_after_add_remember', value:'1'}));
							og.openLink(og.getUrl('account', 'update_user_preference', {name:'access_member_after_add', value: button == 'yes' ? '1' : '0'}));
						}
					
					},
					icon: Ext.MessageBox.QUESTION
				});
	
				Ext.MessageBox.buttonText.yes = old_yes_text;
				Ext.MessageBox.buttonText.no = old_no_text;			
			}

			og.expandMenuPanel({expand: true});
	}
);

og.eventManager.addListener('member tree node click',
	function (node) {
		var interval = setInterval(function(){
			var tree = node.ownerTree;
			var treenode = tree ? tree.getNodeById(node.id) : null;
			if (treenode) {			
				og.Breadcrumbs.refresh(treenode);
				clearInterval(interval);
			}
			
			var tabs_menu = Ext.getCmp('tabs-panel');

			$.each(og.contextManager.dimensionMembers,function(dimId,value){
				if (Array.isArray(value) && value.length > 1){
					/**
					 * Commented out because it's not needed, we don't want to hide tabs for members
					 * because we are now showing the selected one if there are no more members below
					 * 
					 *
					var member = og.getMemberFromOgDimensions(value[1])[0];
					if (typeof member == 'object' && member.dimension_id != ''){
						var has_childs_same_type = og.dimension_object_type_descendants[member.dimension_id][member.object_type_id].indexOf(String(member.object_type_id)) !== -1;

						if (!has_childs_same_type){
							var go_to_first_tab = false;
							var active_tab = tabs_menu.getActiveTab();
							
							$.each(tabs_menu.items.items, function(index,tab){								
								if (tab.dimensionId == member.dimension_id && tab.typeId == member.object_type_id){
									if (active_tab.dimensionId == member.dimension_id && active_tab.typeId == member.object_type_id) {
										go_to_first_tab = true;
									}
									
									$("#tabs-panel__"+tab.id).hide();
									if (!og.hiddenTabs.includes(tab.id)){
										og.hiddenTabs.push(tab.id);
									}																	
								}
							});

							if (go_to_first_tab) {
								if (tabs_menu.items.get('overview-panel')){
									tabs_menu.setActiveTab('overview-panel');
								}else{
									tabs_menu.setActiveTab(tabs_menu.items.items[0]);
								}
							}
						}else{
							$.each(tabs_menu.items.items, function(index,tab){
								if (tab.dimensionId == member.dimension_id && tab.typeId != member.object_type_id){																
									$("#tabs-panel__"+tab.id).show();
									if ( og.hiddenTabs.indexOf(tab.id) !== -1 ){
										og.hiddenTabs.splice(og.hiddenTabs.indexOf(tab.id),1);
									}
								}								
							});
						}
					}
					*/
				}else{
					$.each(tabs_menu.items.items, function(index,item){
						if (item.dimensionId == dimId){
							$("#tabs-panel__"+item.id).show();
							if((ax = og.hiddenTabs.indexOf(item.id)) !== -1) {
								og.hiddenTabs.splice(ax,1);
					        }							
						}
					});
				}
			});

		}, 700);
	}	
);


og.eventManager.addListener('mark_error_field', 
 	function (data){
 		if (data.field) {
 	 		
 			var currentPanel = Ext.getCmp('tabs-panel').getActiveTab();
 			var inputs = $("#" + currentPanel.id + " input");
 			
 	 		if (inputs && inputs.length > 0) {
 	 	 		for (var i=0; i<inputs.length; i++) {
 	 	 			var inp = inputs[i];
 	 	 			var name = $(inp).attr('name');
 	 	 			
 	 	 	 		if (name && name.indexOf("["+data.field+"]") > 0) {
 	 	 	 	 		// add error class to error field
 	 	 	 			$(inp).addClass('field-with-error');
 	 	 	 			// remove error class when writing the input
 	 	 	 			$(inp).keydown(function(){
 	 	 	 	 			$(this).removeClass('field-with-error');
 	 	 	 	 		});

 	 	 	 			// set the input tab visible, if input belongs to a tab
 	 	 	 			var tab = $(inp).closest(".form-tab");
 	 	 	 	 		if ($(tab).length > 0) {
 	 	 	 	 			$(".edit-form-tabs a[href=#"+$(tab).attr('id')+"]").click();
 	 	 	 			}
 	 	 	 	 		
 	 	 	 			break;
 	 	 	 		}
 	 	 		}
 	 	 		
 	 		}
  		}
 	}
);


og.eventManager.addListener('ask to change subtasks dates',
	function (data) {
		var s = data.sd_diff;
		var d = data.dd_diff;

		if (d) {
			var dd_str = (d.days > 0 ? ' '+d.days+' '+lang('days') : '') + (d.hours > 0 ? ', '+d.hours+' '+lang('hours') : '') + 
				(d.mins > 0 ? ', '+d.mins+' '+lang('minutes') : '') + ' '+(d.sign >= 0 ? lang('forward'):lang('backward'));
		}
		if (s) {
			var sd_str = (s.days > 0 ? ' '+s.days+' '+lang('days') : '') + (s.hours > 0 ? ', '+s.hours+' '+lang('hours') : '') + 
				(s.mins > 0 ? ', '+s.mins+' '+lang('minutes') : '') + ' '+(s.sign >= 0 ? lang('forward'):lang('backward'));
		}

		var question = null;
		if (d && s) {
			question = lang('do you want to move subtasks due date X and start date Y', dd_str, sd_str);
		} else if (d) {
			question = lang('do you want to move subtasks due date X', dd_str);
		} else if (s) {
			question = lang('do you want to move subtasks start date X', sd_str);
		}
		if (question) {
			var info = lang('task start or due date has been changed');
			var div = document.createElement('div');
			div.style = "border-radius: 5px; background-color: #fff; padding: 10px; width: 400px;";
			var genid = Ext.id();
			div.innerHTML = '<div><label class="coInputTitle">'+lang('modify subtasks dates')+'</label></div>'+
				'<div id="'+genid+'_question">'+ info + '</br>' + question+'</div>'+
				'<div id="'+genid+'_buttons">'+
				'<button class="yes submit blue">'+lang('yes')+'</button><button class="no submit blue">'+lang('no')+'</button>'+
				'</div><div class="clear"></div>';

			var modal_params = {
				'escClose': false,
				'overlayClose': false,
				'closeHTML': '<a id="'+genid+'_close_link" class="modal-close" title="'+lang('close')+'"></a>',
				'onShow': function (dialog) {
					$("#"+genid+"_close_link").addClass("modal-close-img");
					$("#"+genid+"_buttons").css('text-align', 'right').css('margin', '10px 0');
					$("#"+genid+"_question").css('margin', '10px 0');
					$("#"+genid+"_buttons button.yes").css('margin-right', '10px').click(function(){
						og.openLink(og.getUrl('task', 'advance_subtasks_dates'), {post: {
							task_id: data.task_id,
							dd_diff: d ? Ext.util.JSON.encode(d) : '',
							sd_diff: s ? Ext.util.JSON.encode(s) : ''
						}});
						$('.modal-close').click();
					});
					$("#"+genid+"_buttons button.no").css('margin-right', '10px').click(function(){
						$('.modal-close').click();
					});
			    }
			};
			setTimeout(function() {
				$.modal(div, modal_params);
			}, 100);
		}
	}
);


og.eventManager.addListener('ask to complete subtasks',
	function (data) {
		if (data && data.parent_id) {
			var question = lang('complete task and subtask');
			var div = document.createElement('div');
			var genid = Ext.id();
			div.innerHTML = '<div style="border-radius: 5px; background-color: #fff; padding: 10px; width: 400px;">'+ 
				'<div><label class="coInputTitle">'+lang('update subtasks')+'</label></div>'+
				'<div id="'+genid+'_question">'+ question +'</div>'+
				'<div id="'+genid+'_buttons">'+
				'<button class="yes submit blue">'+lang('yes')+'</button><button class="no submit blue">'+lang('no')+'</button>'+
				'</div><div class="clear"></div></div>';

			var modal_params = {
				'escClose': false,
				'overlayClose': false,
				'closeHTML': '<a id="'+genid+'_close_link" class="modal-close" title="'+lang('close')+'"></a>',
				'onShow': function (dialog) {
					$("#"+genid+"_close_link").addClass("modal-close-img");
					$("#"+genid+"_buttons").css('text-align', 'right').css('margin', '10px 0');
					$("#"+genid+"_question").css('margin', '10px 0');
					$("#"+genid+"_buttons button.yes").css('margin-right', '10px').click(function(){

						var pids = (data.parent_id+"").split(',');
						for (var k=0; k<pids.length; k++) {
						  og.openLink(og.getUrl('task', 'complete_subtasks', {id: pids[k]}), {
							callback: function(success, cbdata) {
								if (success && cbdata && cbdata.tasks) {
									for (var i=0; i<cbdata.tasks.length; i++) {
										var task = cbdata.tasks[i];
										if (task) {
											var task_added = ogTasksCache.addTasks(task);
											ogTasks.UpdateTask(task_added.id, false);
										}
									}
								}
							}
						  });
						}
						$('.modal-close').click();
					});
					$("#"+genid+"_buttons button.no").css('margin-right', '10px').click(function(){
						$('.modal-close').click();
					});
			    }
			};
			setTimeout(function() {
				$.modal(div, modal_params);
			}, 100);
		}
	}
);


og.eventManager.addListener('new user added', 
 	function (data){
 		if (data && data.id > 0) { 
 			og.allUsers[data.id] = data;
 		}
 	}
);


og.eventManager.addListener('scroll to comment', 
 	function (data){
 		if (data && data.comment_id > 0) {
 	 		var interval = setInterval(function() {
	 			var offset = $("#comment"+data.comment_id).offset();
	 			if (offset && offset.top) {
		 			$('.x-panel-body.x-panel-body-noheader').animate({
		 	 			scrollTop: offset.top
		 	 		}, 'slow');
		 	 		clearInterval(interval);
	 			}
 	 		}, 500);
 		}
 	}
);

og.eventManager.addListener('ask to assign default permissions', 
	function (data){
		if (data && data.user_ids.length > 0) {
			var user_names = []; 
			for (var i=0; i<data.user_ids.length; i++) {
				user_names.push(og.allUsers[data.user_ids[i]].name);
			}
			if (confirm(lang('do you want to add default permissions in member for users', data.member.name, user_names.join(', ')))) {
				og.openLink(og.getUrl('member', 'add_default_permissions', {member_id:data.member.id, user_ids:data.user_ids}));
			}
		}
	}
);

og.eventManager.addListener('update last member list groups info', 
	function (data){
		if (!og.member_list_groups_info) og.member_list_groups_info = {};
		for (k in data) {
			if (typeof(k)=='function') continue;
			og.member_list_groups_info[k] = data[k];
		}
	}
);

og.eventManager.addListener('add tasks info to tasks list', 
	function (data) {
		if (data && data.tasks && data.tasks.length > 0) {
			ogTasks.drawTasksRowsAfterAddEdit(data);
		}
	}
);


og.eventManager.addListener('member parent changed', 
	function (data) {
		var tree = Ext.getCmp("dimension-panel-"+data.d);
		if (tree) {
			// update old parent
			var old_parent = tree.getNodeById(data.op);
			if (old_parent && !old_parent.hasChildNodes()) {
				var mobj = old_parent.attributes;
				
				og.updateDimensionTreeNode(data.d, mobj, {});
			}
			
			// ensure that the old parent doesn't have any more childs before removing the expand tool.
			if (old_parent && old_parent.getDepth() > 0) {
				og.openLink(og.getUrl('dimension', 'get_member_childs', { member: data.op, limit: 1, offset: 0, tree_id:tree.id }), {
					hideLoading:true, 
					hideErrors:true,
	    			callback: function(success, data){
	    				//var dimension_tree = Ext.getCmp('dimension-panel-'+data.dimension);
	    				var dimension_tree = Ext.getCmp(data.tree_id);
	    				if (dimension_tree && data.members.length == 0) {
							var p_node = dimension_tree.getNodeById(data.member_id);
							if (p_node) {
								p_node.attributes.expandable = false;
								p_node.attributes.leaf = true;
								p_node.reload();
							}
	    				}
	    			}
	    		});
			}

			// update current parent - only set expandable to true, don't reload from server
			var parent = tree.getNodeById(data.p);
			if (parent) {
				parent.attributes.expandable = true;
				parent.getUI().updateExpandIcon();
			}
		}
	}
);

og.eventManager.addListener('reload custom property definition', 
	function (event_data) {
		if (og.advanced_core && typeof og.advanced_core.load_object_type_name_formulas === 'function') {
			og.advanced_core.load_object_type_name_formulas();
		}
		og.openLink(og.getUrl('object', 'get_cusotm_property_columns'), {
			callback: function(success, data){
				if (typeof data.properties != 'undefined' && !(data.properties instanceof Array )) {
					og.custom_properties_by_type = data.properties;

					var type_name = event_data && event_data.ot ? event_data.ot.name : '';
					if (!type_name) {
						return;
					}

					if (Ext.ComponentMgr && Ext.ComponentMgr.all && Ext.ComponentMgr.all.each) {
						Ext.ComponentMgr.all.each(function(cmp) {
							if (cmp && cmp.id && String(cmp.id).indexOf('member-manager-') === 0
									&& cmp.object_type_name === type_name
									&& typeof cmp.reloadCustomPropertyDefinition === 'function') {
								cmp.reloadCustomPropertyDefinition();
							}
						});
					}

					var manager = Ext.getCmp(type_name + "-manager") || Ext.getCmp(type_name + "s-manager");
					var cm = manager && manager.getColumnModel ? manager.getColumnModel() : null;
					if (cm && cm.config) {
						for (var i=cm.config.length-1; i>=0; i--) {
							if (cm.config[i].id && cm.config[i].id.indexOf("cp_") == 0) {
								cm.config.splice(i, 1);
							}
						}
						manager.hiddenColumnIds = [];
						var type_cps = og.custom_properties_by_type[type_name] || [];
						for (var j=0; j<type_cps.length; j++) {
							var cp = type_cps[j];
							var is_hidden = parseInt(cp.show_in_lists) == 0;
							if (is_hidden) {
								manager.hiddenColumnIds.push('cp_' + cp.id);
							}
							cm.config.push({
								id: 'cp_' + cp.id,
								hidden: is_hidden,
								header: cp.name,
								align: (cp.cp_type=='numeric' || cp.cp_type=='amount') ? 'right' : 'left',
								dataIndex: 'cp_' + cp.id,
								sortable: true,
								renderer: og.clean
							});
						}
						cm.fireEvent('configchange');
						$("#"+manager.id+" .x-panel-body").css('height', '100%');
						manager.load();
					}
				}
			}
		});
	}
);

// hack to prevent toolbars from dissapear, when entenring an object, collapsing the left panel and closing the object => the grid toolbar dissapears
og.eventManager.addListener('after grid panel load', function(data){
	var cp = Ext.getCmp("center-panel");
	if (cp) {
		var cph = cp.getInnerHeight();
		cp.setHeight(cph-1); // change height to fire the resize event, so it relocates the toolbars that were bad positioned
		cp.setHeight(cph); // restore original height
	}

	if (data.man && data.man.id.indexOf('_timeslots_module_grid') >= 0) {
		og.module_timeslots_grid.start_clocks();
	}

	if (data.man && (data.man.id.indexOf('_timeslots_module_grid') >= 0) || data.man.id == 'payment-receipt-manager' || data.man.id == 'expense-manager') {
		// init task column inline actions for time and expenses grids
		og.init_task_link_popovers(data.man.id);
	}
});

og.eventManager.addListener('update tasks in list', function(data) {
	if (data.tasks && data.tasks.length > 0) {
		for (var i=0; i<data.tasks.length; i++) {
			var t = data.tasks[i];
			let skip_get_groups_for_task = false;
			if (data.skip_get_groups_for_task) {
				skip_get_groups_for_task = data.skip_get_groups_for_task;
			}
			ogTasks.drawTaskRowAfterEdit({'task': t}, skip_get_groups_for_task);
		}
	}
});


// after loading the first tab, preload the members of small dimensions
og.eventManager.addListener('tab loaded', 
	function (tab_id) {
		if (!og.simple_member_selectors || !og.simple_member_selectors.store_cache) {
			og.preload_small_dimension_members();
		}
 	}
);

og.eventManager.addListener('show error message', function(data) {
	if (data && data.message) {
		og.err(data.message);
	}
});



og.eventManager.addListener('prompt user trash objects',
	function (data) {
		
		if (data && data.ids && data.ids.length) {
			var question = data.message;
			var div = document.createElement('div');
			var genid = Ext.id();
			div.innerHTML = '<div style="border-radius: 5px; background-color: #fff; padding: 10px; width: 400px;">'+ 
				'<div><label class="coInputTitle">'+lang('confirm delete task')+'</label></div>'+
				'<div id="'+genid+'_question">'+ question +'</div>'+
				'<div id="'+genid+'_buttons">'+
				'<button class="yes submit blue">'+lang('yes')+'</button><button class="no submit blue">'+lang('no')+'</button>'+
				'</div><div class="clear"></div></div>';

			var modal_params = {
				'escClose': false,
				'overlayClose': false,
				'closeHTML': '<a id="'+genid+'_close_link" class="modal-close" title="'+lang('close')+'"></a>',
				'onShow': function (dialog) {
					$("#"+genid+"_close_link").addClass("modal-close-img");
					$("#"+genid+"_buttons").css('text-align', 'right').css('margin', '10px 0');
					$("#"+genid+"_question").css('margin', '10px 0');
					$("#"+genid+"_buttons button.yes").css('margin-right', '10px').click(function(){

						var params = {
							prompt_confirmed: 1,
							req_channel: data.req_channel
						};
						if (data.from_view) {
							params.object_id = data.ids[0];
						} else {
							params.ids = data.ids;
							params.reload = 1;
						}

						og.openLink(og.getUrl('object', 'trash', params), {
							callback: function(success, cbdata) {
								if (success) {
								//	og.eventManager.fireEvent('reload current panel');
								}
							}
						});
						$('.modal-close').click();
					});
					$("#"+genid+"_buttons button.no").css('margin-right', '10px').click(function(){
						$('.modal-close').click();
					});
			    }
			};
			setTimeout(function() {
				$.modal(div, modal_params);
			}, 100);
		}
	}
);

/**
 * Prompt user to remove task
 * 
 * This function is called when task is dragged and dropped to a new member.
 * It shows a dialog with a question asking whether to remove task.
 * If user clicks yes, it will remove the task and then continue with the reclassification of the objects.
 * If user clicks no, it will just close the dialog and will not remove the task or continue with the reclassification.
 * 
 * The function takes an object with the following parameters:
 * - message: The message to show in the dialog.
 * - question: The question to ask the user.
 * - title: The title of the dialog.
 * - ids: The ids of the tasks to remove.
 * - member_id: The id of the member that the task is associated with.
 * - reclassify_in_associations: Whether to reclassify the task in associations.
 * - remove_prev: Whether to remove the previous task.
 * 
 * @param {Object} data The object with the parameters.
 */
og.eventManager.addListener('dragdrop ask to remove task',
	function (data) {
		
		if (data && data.message) {
			var message = data.message;
			var question = data.question;
			var div = document.createElement('div');
			var genid = Ext.id();
			div.innerHTML = '<div style="border-radius: 5px; background-color: #fff; padding: 10px; width: 500px; font-size: 14px;">'+ 
				'<div id="'+genid+'_message" style="margin: 10px 0;">'+ message +'</div>'+
				'<div id="'+genid+'_question" style="margin: 10px 0;">'+ question +'</div>'+
				'<div id="'+genid+'_buttons" style="text-align: right; margin: 10px 0px;">'+
				'<button class="yes submit blue">'+lang('proceed')+'</button><button class="no submit blue">'+lang('cancel')+'</button>'+
				'</div><div class="clear"></div></div>';

			var modal_params = {
				'escClose': false,
				'overlayClose': false,
				'closeHTML': '<a id="'+genid+'_close_link" class="modal-close" title="'+lang('close')+'"></a>',
				'onShow': function (dialog) {
					
					// no button
					$("#"+genid+"_buttons button.no").css('margin-right', '10px').click(function(){
						// only close this dialog if user clicks no
						$('.modal-close').click();
					});
					// yes button
					$("#"+genid+"_buttons button.yes").css('margin-right', '10px').click(function(){
						// close this dialog
						$('.modal-close').click();
						// callback function to be called after reclassification
						let callback_fn = function() {
							// reload current panel after reclassification
							og.eventManager.fireEvent('reload current panel');
						}
						// call the objects' reclassification function indicating that we want to remove the related task
						og.call_add_objects_to_member(null, data.ids, data.member_id, null, data.reclassify_in_associations, data.remove_prev, callback_fn, null, true);
					});

			    }
			};
			setTimeout(function() {
				$.modal(div, modal_params);
			}, 100);			
		}
	}
);



/**
 * Shows a dialog asking whether to reclassify timeslots and assign a task to some objects.
 * 
 * This is called when a user tries to assign a task to some timeslots that are not classified to the same client/project. 
 * The dialog asks whether to reclassify the timeslots and assign the task.
 * If the user clicks yes, it will reclassify the timeslots and assign the task. If the user clicks no,
 * it will just close the dialog and will not reclassify the timeslots or assign the task.
 * 
 * The function takes an object with the following parameters:
 * - message: The message to show in the dialog.
 * - question: The question to ask the user.
 * - title: The title of the dialog.
 * - object_ids: The ids of the objects that the task should be assigned to.
 * - task_id: The id of the task.
 * - request_channel: The channel to use for the request.
 * - inline_action: The inline action to use for the request.
 *
 * @param {Object} data The object with the parameters.
 */
og.eventManager.addListener('ask to reclassify timeslots in task members and assign task',
	function (data) {
		
		if (data && data.message) {
			var title = data.title;
			var message = data.message;
			var question = data.question;
			var div = document.createElement('div');
			var genid = Ext.id();
			div.innerHTML = '<div style="border-radius: 5px; background-color: #fff; padding: 10px; width: 500px; font-size: 14px;">'+ 
				'<div id="'+genid+'_message" style="margin: 10px 0;">'+ message +'</div>'+
				'<div id="'+genid+'_question" style="margin: 10px 0;" class="bold">'+ question +'</div>'+
				'<div id="'+genid+'_buttons" style="text-align: right; margin: 10px 0px;">'+
				'<button class="yes submit blue">'+lang('proceed')+'</button><button class="no submit blue">'+lang('cancel')+'</button>'+
				'</div><div class="clear"></div></div>';

			var modal_params = {
				'escClose': false,
				'overlayClose': false,
				'closeHTML': '<a id="'+genid+'_close_link" class="modal-close" title="'+lang('close')+'"></a>',
				'onShow': function (dialog) {
					
					// no button
					$("#"+genid+"_buttons button.no").css('margin-right', '10px').click(function(){
						// only close this dialog if user clicks no
						$('.modal-close').click();
					});

					// yes button
					$("#"+genid+"_buttons button.yes").css('margin-right', '10px').click(function(){
						// close this dialog
						$('.modal-close').click();

						// call the assign task to timeslots function, with parameter to reclassify timeslots
						og.openLink(og.getUrl('time', 'assign_task_to_timeslots'), {
							post: {
								object_ids: data.object_ids.join(','),
								task_id: data.task_id,
								req_channel: data.request_channel,
								inline_action: data.inline_action,
								do_reclassify_timeslots: true
							}
						});
					});

			    }
			};
			setTimeout(function() {
				$.modal(div, modal_params);
			}, 100);			
		}
	}
);

</script>