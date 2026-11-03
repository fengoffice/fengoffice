<?php

  /**
  * Date value that can be left empty
  */
  class OptionalDateConfigHandler extends ConfigHandler {

    /**
    * Render form control
    *
    * @param string $control_name
    * @return string
    */
    function render($control_name) {
      return pick_date_widget2($control_name, $this->getValue());
    } // render

    /**
    * Convert $value to raw value
    *
    * @param mixed $value DateTimeValue or string in the user date format
    * @return string
    */
    protected function phpToRaw($value) {
      if (is_string($value)) {
        try {
          $value = trim($value) == '' ? null : getDateValue($value, null);
        } catch (Exception $e) {
          $value = null;
        }
      }
      return $value instanceof DateTimeValue ? $value->toMySQL() : '';
    } // phpToRaw

    /**
    * Convert raw value to php
    *
    * @param string $value
    * @return DateTimeValue|null
    */
    protected function rawToPhp($value) {
      if (trim((string)$value) == '' || $value == EMPTY_DATETIME) {
        return null;
      }
      return DateTimeValueLib::makeFromString($value);
    } // rawToPhp

  } // OptionalDateConfigHandler

?>
