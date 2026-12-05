<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Services\AdminDashboard;
use App\Support\BusinessTime;
use Illuminate\Http\Request;
class DashboardController extends Controller {
 public function balances(Request $r,AdminDashboard $dashboard){
  $user=$r->user();
  abort_unless($user->hasAdminPermission('orders.view') && !$user->isWarehouseOnly(),403);
  $kind=$r->query('kind')==='refunds'?'refunds':'dues';
  $query=\Illuminate\Support\Facades\DB::query()->fromSub($dashboard->balancesWithCustomerNames(),'b')->where('balance_cents',$kind==='refunds'?'<':'>',0);
  $total=abs((int)(clone $query)->sum('balance_cents'));
  $rows=$query->orderBy('balance_cents',$kind==='refunds'?'asc':'desc')->orderBy('id')->paginate(25)->withQueryString();
  return view('admin.dashboard-balances',compact('rows','kind','total'));
 }
 public function __invoke(Request $r,AdminDashboard $dashboard){
  $dates = $r->validate(['from' => ['required_with:to', 'date_format:Y-m-d'], 'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from']]);
  $month = BusinessTime::today()->startOfMonth();
  $from = isset($dates['from']) ? BusinessTime::local(BusinessTime::start($dates['from'])) : $month;
  $to = isset($dates['to']) ? BusinessTime::local(BusinessTime::start($dates['to'])) : $month->endOfMonth()->startOfDay();

  if ($dates === [] && in_array($days = $r->integer('days'), [7, 30, 90], true)) {
   return view('admin.dashboard', $dashboard->build($r->user(), $days));
  }

  return view('admin.dashboard', $dashboard->build($r->user(), $from, $to));
 }
}
