<?php

  /**
  * Optional date that shows how many days are left until it expires
  */
  class ExpirationDateConfigHandler extends OptionalDateConfigHandler {

    /**
    * Render form control
    *
    * @param string $control_name
    * @return string
    */
    function render($control_name) {
      $html = parent::render($control_name);

      $value = $this->getValue();
      if (!$value instanceof DateTimeValue || $value->getTimestamp() <= 0) {
        return $html;
      }

      $days_left = (int)floor(($value->getTimestamp() - time()) / 86400);
      if ($value->getTimestamp() <= time()) {
        $color = '#d32f2f';
        $text = lang('expired');
      } else if ($days_left == 0) {
        $color = '#ed6c02';
        $text = lang('expires today');
      } else {
        $color = $days_left <= 30 ? '#ed6c02' : '#2e7d32';
        $text = lang('expires in x days', $days_left);
      }
      // the date widget is rendered as a table, so the text goes below it
      return $html . '<div style="margin-top:4px;font-weight:bold;color:' . $color . ';">' . clean($text) . '</div>';
    } // render

  } // ExpirationDateConfigHandler

?>
