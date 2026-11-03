og.DateField = function(config) {
	if (!config) config = {};
	
	Ext.apply(this, config, {
		format: og.preferences['date_format'],
		altFormats: lang('date format alternatives'),
		width: 120,
		enableKeyEvents: true
	});
	
	og.DateField.superclass.constructor.call(this, config);
	
};


Ext.extend(og.DateField, Ext.form.DateField,{
	// Ext 2.2 DateField only setValue() on picker select and fires change on blur.
	// Calculated CPs (and any other change listener) need the new value immediately.
	menuListeners : {
		select: function(m, d){
			var old = this.getValue();
			this.setValue(d);
			this.startValue = this.getValue();
			this.fireEvent('select', this, d);
			if (String(d) !== String(old)) {
				this.fireEvent('change', this, d, old);
			}
		},
		show : function(){
			this.onFocus();
		},
		hide : function(){
			this.focus.defer(10, this);
			var ml = this.menuListeners;
			this.menu.un("select", ml.select, this);
			this.menu.un("show", ml.show, this);
			this.menu.un("hide", ml.hide, this);
		}
	},
	onTriggerClick : function(){
        if(this.disabled){
            return;
        }
        if(this.menu == null){
            this.menu = new Ext.menu.DateMenu();
            
            if (this.picker_select_listener && typeof(this.picker_select_listener) == 'function') {
            	this.menu.picker.addListener("select", this.picker_select_listener);
            }
        }
        Ext.apply(this.menu.picker,  {
        	nextText: lang('next month'),
			prevText: lang('prev month'),
			todayText: lang('today'),
			monthNames: [lang('month 1'), lang('month 2'), lang('month 3'), lang('month 4'), lang('month 5'), lang('month 6'), lang('month 7'), lang('month 8'), lang('month 9'), lang('month 10'), lang('month 11'), lang('month 12')],
			dayNames:[lang('sunday'), lang('monday'), lang('tuesday'), lang('wednesday'), lang('thursday'), lang('friday'), lang('saturday')],
			monthYearText: '',
			todayTip: lang('today'),
            minDate : this.minValue,
            maxDate : this.maxValue,
            disabledDatesRE : this.ddMatch,
            disabledDatesText : this.disabledDatesText,
            disabledDays : this.disabledDays,
            disabledDaysText : this.disabledDaysText,
            format : this.format,
            showToday : this.showToday,
            minText : String.format(this.minText, this.formatDate(this.minValue)),
            maxText : String.format(this.maxText, this.formatDate(this.maxValue)),
            startDay: og.preferences['start_monday'] ? 1 : 0
        });
        this.menu.on(Ext.apply({}, this.menuListeners, {
            scope:this
        }));
        this.menu.picker.setValue(this.getValue() || new Date());
        this.menu.show(this.el, "tl-bl?");
    }
});