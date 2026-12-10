<%-- The choices as one radio list, in date order. The script turns it into a day first, then a time; without script the
     list works as it is. --%>
<ul $AttributesHTML>
    <% loop $Options %>
        <li class="$Class" data-contexts="$Contexts"<% if $Day %> data-day="$Day"<% end_if %> data-day-name="$DayName.ATT" data-day-date="$DayDate.ATT">
            <input id="$ID"
                   class="radio"
                   name="$Name"
                   type="radio"
                   role="$Role"
                   value="$Value"
                   <% if $isChecked %>checked<% end_if %>
                   <% if $isDisabled %>disabled<% end_if %>
            />
            <label class="form-label" for="$ID"><% if $Time %><span data-schedule-day-part>$DayShort </span><span data-schedule-time-part>$Time</span><% else %>$Title<% end_if %></label>
        </li>
    <% end_loop %>
</ul>
<p class="message warning" data-schedule-empty hidden><%t SilverShop\DeliveryScheduling\Forms\SchedulePickerField.NoneForMethod 'No dates are available for this choice right now; we will contact you to arrange a date.' %></p>
