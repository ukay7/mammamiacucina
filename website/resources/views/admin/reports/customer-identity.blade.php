<strong class="report-customer-name">{{ \App\Services\BusinessReports::customerName($row) }} <x-business-customer-icon :customer="$row" :embedded="!empty($print)" /></strong>
@if(empty($print) && filled($row->business_name ?? null))
    <small>Contact: {{ trim($row->first_name.' '.$row->last_name) }}</small>
@endif
