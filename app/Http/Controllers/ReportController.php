<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\Deal;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function index(Request $request)
    {
        $startDateVal = $request->input('start_date');
        $startDate = null;
        if ($startDateVal) {
            if (preg_match('/^\d{4}-\d{2}$/', $startDateVal)) {
                $startDateVal .= '-01';
            }
            $startDate = Carbon::parse($startDateVal);
        }

        $endDateVal = $request->input('end_date');
        $endDate = null;
        if ($endDateVal) {
            if (preg_match('/^\d{4}-\d{2}$/', $endDateVal)) {
                $endDate = Carbon::parse($endDateVal)->endOfMonth();
            } else {
                $endDate = Carbon::parse($endDateVal);
            }
        }
        $department = $request->input('department');
        $customerName = $request->input('customer_name');
        $stageFilter = $request->input('stage');
        $reportType = $request->input('report_type');

        $stages = [
            'Planned to Meet',
            'Introductory meeting',
            'Brief Stage',
            'Working on pitch',
            'Pitched',
            'Objection handling',
            'Finalizing terms',
            'Closed Won',
            'Rejected'
        ];

        $user = auth()->user();
        $isRestricted = !$user->hasAdminPrivileges();

        // Category Mappings
        $sbuDepts = ['Creative', 'Digital', 'Tech', 'PM', 'Corporate'];
        $salesDepts = ['AM', 'BD'];

        // Base Query with RBAC & Filters
        $applyFilters = function ($query) use ($startDate, $endDate, $department, $customerName, $isRestricted, $user, $sbuDepts, $salesDepts) {
            if ($startDate && $endDate) {
                $query->whereBetween('close_date', [$startDate->startOfDay(), $endDate->endOfDay()]);
            } elseif ($startDate) {
                $query->where('close_date', '>=', $startDate->startOfDay());
            } elseif ($endDate) {
                $query->where('close_date', '<=', $endDate->endOfDay());
            }

            if ($department) {
                if ($department === 'SBU') {
                    $query->where(function($q) use ($sbuDepts) {
                        foreach ($sbuDepts as $dept) {
                            $q->orWhereJsonContains('department_split', [['department' => $dept]]);
                        }
                    });
                } elseif ($department === 'Sales') {
                    $query->where(function($q) use ($salesDepts) {
                        foreach ($salesDepts as $dept) {
                            $q->orWhereJsonContains('department_split', [['department' => $dept]]);
                        }
                    });
                } else {
                    $query->whereJsonContains('department_split', [['department' => $department]]);
                }
            }

            if ($customerName) {
                $query->whereHas('customer', function ($q) use ($customerName) {
                    $q->where('name', 'LIKE', "%{$customerName}%");
                });
            }

            if ($isRestricted) {
                $query->where(function ($q) use ($user) {
                    // Own deals
                    $q->where('user_id', $user->id)
                      // Team member deals
                      ->orWhereHas('teamMembers', function ($tm) use ($user) {
                          $tm->where('users.id', $user->id);
                      });
                    
                    // Department split check (if user has a department)
                    if ($user->department) {
                        $q->orWhereJsonContains('department_split', [['department' => $user->department]]);
                    }
                    
                    // HOD specific: subordinates
                    if ($user->role === 'HOD') {
                        // Deals owned by subordinates
                        $subordinateIds = \App\Models\User::where('supervisor_id', $user->id)->pluck('id');
                        if ($subordinateIds->isNotEmpty()) {
                            $q->orWhereIn('user_id', $subordinateIds);
                        }
                    }
                });
            }
            return $query;
        };

        $dealQuery = $applyFilters(Deal::query());
        if ($stageFilter) {
            $dealQuery->where('stage', $stageFilter);
        }

        // Apply Report Type Filters (These should work ON TOP of other filters for consistency)
        if ($reportType === 'pending') {
            $dealQuery->whereNotIn('stage', ['Closed Won', 'Rejected']);
        } elseif ($reportType === 'complete') {
            $dealQuery->where('stage', 'Closed Won');
        } elseif ($reportType === 'deadlines') {
            $dealQuery->whereNotNull('close_date')
                ->where('close_date', '>=', now()->toDateString());
        }
        
        // Sorting
        if ($reportType === 'deadlines') {
            $dealQuery->orderBy('close_date', 'asc');
        } else {
            $dealQuery->latest();
        }

        $invoiceQuery = Invoice::with('customer', 'estimate.deal')
            ->where('invoices.is_proforma', false);
        if ($startDate && $endDate) {
            $invoiceQuery->whereBetween('invoices.created_at', [$startDate->startOfDay(), $endDate->endOfDay()]);
        } elseif ($startDate) {
            $invoiceQuery->where('invoices.created_at', '>=', $startDate->startOfDay());
        } elseif ($endDate) {
            $invoiceQuery->where('invoices.created_at', '<=', $endDate->endOfDay());
        }
        
        // Add table name to dealQuery as well if it's used in joins later
        // (Currently not used in joins that would cause ambiguity, but good practice)

        if ($department) {
            $invoiceQuery->whereHas('estimate.deal', function ($q) use ($department, $sbuDepts, $salesDepts) {
                if ($department === 'SBU') {
                    $q->where(function($sq) use ($sbuDepts) {
                        foreach ($sbuDepts as $dept) {
                            $sq->orWhereJsonContains('department_split', [['department' => $dept]]);
                        }
                    });
                } elseif ($department === 'Sales') {
                    $q->where(function($sq) use ($salesDepts) {
                        foreach ($salesDepts as $dept) {
                            $sq->orWhereJsonContains('department_split', [['department' => $dept]]);
                        }
                    });
                } else {
                    $q->whereJsonContains('department_split', [['department' => $department]]);
                }
            });
        }

        if ($customerName) {
            $invoiceQuery->whereHas('customer', function ($q) use ($customerName) {
                $q->where('name', 'LIKE', "%{$customerName}%");
            });
        }

        if ($isRestricted) {
            $invoiceQuery->where(function ($q) use ($user) {
                $q->whereHas('estimate.deal', function ($dq) use ($user) {
                    $dq->where(function ($sq) use ($user) {
                        // Own deals
                        $sq->where('user_id', $user->id)
                          // Team member deals
                          ->orWhereHas('teamMembers', function ($tm) use ($user) {
                              $tm->where('users.id', $user->id);
                          });
                        
                        // Department split check (if user has a department)
                        if ($user->department) {
                            $sq->orWhereJsonContains('department_split', [['department' => $user->department]]);
                        }
                        
                        // HOD specific: subordinates
                        if ($user->role === 'HOD') {
                            $subordinateIds = \App\Models\User::where('supervisor_id', $user->id)->pluck('id');
                            if ($subordinateIds->isNotEmpty()) {
                                $sq->orWhereIn('user_id', $subordinateIds);
                            }
                        }
                    });
                });
            });
        }

        // Unified Split Calculation Logic is now handled via private method $this->calculateDealSplits()

        // Fetch all deals with estimates and items for metrics
        $allReportDeals = (clone $dealQuery)->with(['estimates.items', 'estimates.thirdPartyCosts'])->get();
        $allReportDeals->each(function($deal) use ($request, $user, $isRestricted) {
            $this->calculateDealSplits($deal, $request, $user, $isRestricted);
        });

        // Expanded Metrics
        $totalDealRevenue = $allReportDeals->sum('revenue');
        $openDealsCount = $allReportDeals->whereIn('stage', ['Planned to Meet', 'Introductory meeting', 'Brief Stage', 'Working on pitch', 'Pitched', 'Objection handling', 'Finalizing terms'])->count();
        $weightedRevenue = $allReportDeals->whereIn('stage', ['Planned to Meet', 'Introductory meeting', 'Brief Stage', 'Working on pitch', 'Pitched', 'Objection handling', 'Finalizing terms'])->sum('revenue');
        $approvedRevenue = $allReportDeals->where('stage', 'Closed Won')->sum('revenue');
        $newDeals30 = Deal::where('created_at', '>=', now()->subDays(30));
        if ($isRestricted) {
            $newDeals30->where(function ($q) use ($user) {
                // Own deals
                $q->where('user_id', $user->id)
                  // Team member deals
                  ->orWhereHas('teamMembers', function ($tm) use ($user) {
                      $tm->where('users.id', $user->id);
                  });
                
                // Department split check (if user has a department)
                if ($user->department) {
                    $q->orWhereJsonContains('department_split', [['department' => $user->department]]);
                }
                
                // HOD specific: subordinates
                if ($user->role === 'HOD') {
                    $subordinateIds = \App\Models\User::where('supervisor_id', $user->id)->pluck('id');
                    if ($subordinateIds->isNotEmpty()) {
                        $q->orWhereIn('user_id', $subordinateIds);
                    }
                }
            });
        }
        $newDeals30Revenue = $allReportDeals->where('created_at', '>=', now()->subDays(30))->sum('revenue');

        $avgDealAge = $allReportDeals->avg(function($deal) {
            return now()->diffInDays($deal->created_at);
        }) ?: 0;

        $invoicedAmount = (clone $invoiceQuery)
            ->join('invoice_items', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->sum('invoice_items.amount');
            
        $paymentCollected = (clone $invoiceQuery)
            ->where('invoices.status', 'paid')
            ->join('invoice_items', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->sum('invoice_items.amount');
            
        $pendingAmount = (clone $invoiceQuery)
            ->where('invoices.status', '!=', 'paid')
            ->join('invoice_items', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->sum('invoice_items.amount');

        // Legacy variable for view compatibility if needed
        $revenue = $paymentCollected;
        $dealsRevenue = $totalDealRevenue;

        // Data for Charts
        $dailyRevenue = (clone $invoiceQuery)
            ->where('invoices.status', 'paid')
            ->join('invoice_items', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->select(DB::raw('DATE(invoices.created_at) as report_date'), DB::raw('SUM(invoice_items.amount) as total'))
            ->groupBy(DB::raw('DATE(invoices.created_at)'))
            ->orderBy('report_date')
            ->get();

        $dealsByStage = $allReportDeals->groupBy('stage')->map(function ($group, $stage) {
            return (object)[
                'stage' => $stage,
                'count' => $group->count(),
                'total' => $group->sum('revenue')
            ];
        })->values();

        $revenueByDeptQuery = DB::table('invoices')
            ->join('quotations', 'invoices.quotation_id', '=', 'quotations.id')
            ->join('deals', 'quotations.deal_id', '=', 'deals.id')
            ->where('invoices.status', 'paid');
        if ($startDate && $endDate) {
            $revenueByDeptQuery->whereBetween('invoices.created_at', [$startDate, $endDate]);
        } elseif ($startDate) {
            $revenueByDeptQuery->where('invoices.created_at', '>=', $startDate);
        } elseif ($endDate) {
            $revenueByDeptQuery->where('invoices.created_at', '<=', $endDate);
        }

        if ($isRestricted) {
            $revenueByDeptQuery->where(function ($q) use ($user) {
                // Own deals
                $q->where('deals.user_id', $user->id)
                  // Team member deals
                  ->orWhereExists(function ($qe) use ($user) {
                      $qe->select(DB::raw(1))
                         ->from('deal_user')
                         ->whereColumn('deal_user.deal_id', 'deals.id')
                         ->where('deal_user.user_id', $user->id);
                  });
                
                // Department split check (if user has a department)
                if ($user->department) {
                    $q->orWhereJsonContains('deals.department_split', [['department' => $user->department]]);
                }
                
                // HOD specific: subordinates
                if ($user->role === 'HOD') {
                    $subordinateIds = \App\Models\User::where('supervisor_id', $user->id)->pluck('id');
                    if ($subordinateIds->isNotEmpty()) {
                        $q->orWhereIn('deals.user_id', $subordinateIds);
                    }
                }
            });
        }

        if ($department) {
            if ($department === 'SBU') {
                $revenueByDeptQuery->where(function($q) use ($sbuDepts) {
                    foreach ($sbuDepts as $dept) {
                        $q->orWhereJsonContains('deals.department_split', [['department' => $dept]]);
                    }
                });
            } elseif ($department === 'Sales') {
                $revenueByDeptQuery->where(function($q) use ($salesDepts) {
                    foreach ($salesDepts as $dept) {
                        $q->orWhereJsonContains('deals.department_split', [['department' => $dept]]);
                    }
                });
            } else {
                $revenueByDeptQuery->whereJsonContains('deals.department_split', [['department' => $department]]);
            }
        }

        $revenueByDept = $revenueByDeptQuery
            ->join('invoice_items', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->select('deals.type', DB::raw('SUM(invoice_items.amount) as total'))
            ->groupBy('deals.type')
            ->get();

        // Use Deals as the primary source for the Detailed Report to ensure all matching counts are visible
        $detailedData = (clone $dealQuery)
            ->with(['owner', 'customer', 'estimates.items', 'estimates.thirdPartyCosts', 'estimates.invoices.items'])
            ->latest()
            ->paginate(25);

        $detailedData->each(function($deal) use ($request, $user, $isRestricted) {
            $this->calculateDealSplits($deal, $request, $user, $isRestricted);
            $deal->first_invoice_item = $this->prepareDetailedReportItem($deal);
        });

        $incomeBreakdown = [];
        // Stats for Quick Link cards - Must match the table's filter logic exactly!
        $pendingCount = $applyFilters(Deal::query());
        if ($stageFilter) $pendingCount->where('stage', $stageFilter);
        $pendingCount = $pendingCount->whereNotIn('stage', ['Closed Won', 'Rejected'])->count();

        $completeCount = $applyFilters(Deal::query());
        if ($stageFilter) $completeCount->where('stage', $stageFilter);
        $completeCount = $completeCount->where('stage', 'Closed Won')->count();

        $deadlineCount = $applyFilters(Deal::query());
        if ($stageFilter) $deadlineCount->where('stage', $stageFilter);
        $deadlineCount = $deadlineCount->whereNotNull('close_date')->where('close_date', '>=', now()->toDateString())->count();

        // Petty Cash Approved & Settled Metrics (Only for Management and Finance Admin)
        $pettyCashTotal = 0;
        $pettyCashCount = 0;
        if ($user->hasAdminPrivileges()) {
            $pettyCashQuery = \App\Models\PettyCashRequest::whereIn('status', ['approved', 'iou_issued', 'settled']);
            if ($startDate && $endDate) {
                $pettyCashQuery->where(function($q) use ($startDate, $endDate) {
                    $q->whereBetween('issued_at', [$startDate->startOfDay(), $endDate->endOfDay()])
                      ->orWhere(function($sq) use ($startDate, $endDate) {
                          $sq->whereNull('issued_at')->whereBetween('created_at', [$startDate->startOfDay(), $endDate->endOfDay()]);
                      });
                });
            } elseif ($startDate) {
                $pettyCashQuery->where(function($q) use ($startDate) {
                    $q->where('issued_at', '>=', $startDate->startOfDay())
                      ->orWhere(function($sq) use ($startDate) {
                          $sq->whereNull('issued_at')->where('created_at', '>=', $startDate->startOfDay());
                      });
                });
            } elseif ($endDate) {
                $pettyCashQuery->where(function($q) use ($endDate) {
                    $q->where('issued_at', '<=', $endDate->endOfDay())
                      ->orWhere(function($sq) use ($endDate) {
                          $sq->whereNull('issued_at')->where('created_at', '<=', $endDate->endOfDay());
                      });
                });
            }

            if ($department) {
                $pettyCashQuery->where('department', $department);
            }

            $pettyCashTotal = (float) $pettyCashQuery->sum('total_amount');
            $pettyCashCount = (int) $pettyCashQuery->count();
        }

        return view('reports.index', compact(
            'startDate',
            'endDate',
            'department',
            'isRestricted',
            'totalDealRevenue',
            'openDealsCount',
            'weightedRevenue',
            'approvedRevenue',
            'newDeals30Revenue',
            'avgDealAge',
            'invoicedAmount',
            'paymentCollected',
            'pendingAmount',
            'revenue',
            'dealsRevenue',
            'dailyRevenue',
            'dealsByStage',
            'revenueByDept',
            'detailedData',
            'customerName',
            'stageFilter',
            'stages',
            'incomeBreakdown',
            'reportType',
            'pendingCount',
            'completeCount',
            'deadlineCount',
            'pettyCashTotal',
            'pettyCashCount'
        ));
    }

    public function exportCsv(Request $request)
    {
        $startDateVal = $request->input('start_date');
        $startDate = null;
        if ($startDateVal) {
            if (preg_match('/^\d{4}-\d{2}$/', $startDateVal)) {
                $startDateVal .= '-01';
            }
            $startDate = Carbon::parse($startDateVal);
        }

        $endDateVal = $request->input('end_date');
        $endDate = null;
        if ($endDateVal) {
            if (preg_match('/^\d{4}-\d{2}$/', $endDateVal)) {
                $endDate = Carbon::parse($endDateVal)->endOfMonth();
            } else {
                $endDate = Carbon::parse($endDateVal);
            }
        }
        $department = $request->input('department');
        $customerName = $request->input('customer_name');
        $stageFilter = $request->input('stage');
        $type = $request->input('type', 'deals');
        $reportType = $request->input('report_type');
        $scope = $request->input('scope', 'filtered'); // 'filtered' or 'all'

        $user = auth()->user();
        $isRestricted = !$user->hasAdminPrivileges();

        // Category Mappings
        $sbuDepts = ['Creative', 'Digital', 'Tech', 'PM', 'Corporate'];
        $salesDepts = ['AM', 'BD'];

        if ($type === 'petty_cash') {
            if (!$user->hasAdminPrivileges()) {
                abort(403, 'Unauthorized. Only Management and Finance Admin can export Petty Cash reports.');
            }

            $query = \App\Models\PettyCashRequest::with(['user', 'items.category'])
                ->whereIn('status', ['approved', 'iou_issued', 'settled']);

            if ($startDate && $endDate) {
                $query->where(function($q) use ($startDate, $endDate) {
                    $q->whereBetween('issued_at', [$startDate->startOfDay(), $endDate->endOfDay()])
                      ->orWhere(function($sq) use ($startDate, $endDate) {
                          $sq->whereNull('issued_at')->whereBetween('created_at', [$startDate->startOfDay(), $endDate->endOfDay()]);
                      });
                });
            } elseif ($startDate) {
                $query->where(function($q) use ($startDate) {
                    $q->where('issued_at', '>=', $startDate->startOfDay())
                      ->orWhere(function($sq) use ($startDate) {
                          $sq->whereNull('issued_at')->where('created_at', '>=', $startDate->startOfDay());
                      });
                });
            } elseif ($endDate) {
                $query->where(function($q) use ($endDate) {
                    $q->where('issued_at', '<=', $endDate->endOfDay())
                      ->orWhere(function($sq) use ($endDate) {
                          $sq->whereNull('issued_at')->where('created_at', '<=', $endDate->endOfDay());
                      });
                });
            }

            if ($department) {
                $query->where('department', $department);
            }

            $requests = $query->orderBy('issued_at', 'desc')->orderBy('created_at', 'desc')->get();

            // Collect all unique job numbers to preload customer names efficiently
            $allJobNumbers = [];
            foreach ($requests as $pc) {
                if (!empty($pc->job_number)) {
                    $parts = explode(',', $pc->job_number);
                    foreach ($parts as $p) {
                        $trimmed = trim($p);
                        if ($trimmed !== '') {
                            $allJobNumbers[] = $trimmed;
                        }
                    }
                }
            }
            $allJobNumbers = array_values(array_unique($allJobNumbers));

            $jobCustomerMap = [];
            if (!empty($allJobNumbers)) {
                $deals = \App\Models\Deal::whereIn('job_number', $allJobNumbers)->with('customer')->get();
                foreach ($deals as $deal) {
                    $cName = $deal->customer->name ?? ($deal->customer_name ?? null);
                    if ($cName) {
                        $jobCustomerMap[$deal->job_number] = $cName;
                    }
                }
            }

            $filename = "petty_cash_report_" . now()->format('YmdHis') . ".csv";
            $headers = ['Date', 'Voucher No.', 'User', 'Department', 'Job No.', 'Customer', 'Expense Category', 'Description', 'Amount'];

            $callback = function () use ($requests, $headers, $jobCustomerMap) {
                $file = fopen('php://output', 'w');
                fputcsv($file, $headers, ',', '"', "\\");

                foreach ($requests as $pc) {
                    $dateStr = $pc->issued_at ? $pc->issued_at->format('Y-m-d') : ($pc->created_at ? $pc->created_at->format('Y-m-d') : '');
                    $voucherNo = $pc->display_reference;
                    $userName = $pc->user->name ?? 'N/A';
                    $department = $pc->department ?: ($pc->user->department ?? 'N/A');
                    $jobNo = $pc->job_number ?: '-';

                    // Resolve customer(s) from job number(s)
                    $customerNames = [];
                    if (!empty($pc->job_number)) {
                        $parts = explode(',', $pc->job_number);
                        foreach ($parts as $p) {
                            $trimmed = trim($p);
                            if (isset($jobCustomerMap[$trimmed])) {
                                $customerNames[] = $jobCustomerMap[$trimmed];
                            }
                        }
                    }
                    $customerStr = !empty($customerNames) ? implode(', ', array_unique($customerNames)) : '-';

                    if ($pc->items && $pc->items->isNotEmpty()) {
                        foreach ($pc->items as $item) {
                            $categoryName = $item->category->name ?? ($pc->is_iou ? 'IOU Cash Advance' : 'General');
                            $description = $item->description ?: ($pc->extra_notes ?: '-');
                            $amount = number_format((float)$item->amount, 2, '.', '');

                            fputcsv($file, [
                                $dateStr,
                                $voucherNo,
                                $userName,
                                $department,
                                $jobNo,
                                $customerStr,
                                $categoryName,
                                $description,
                                $amount,
                            ], ',', '"', "\\");
                        }
                    } else {
                        // Fallback if request has no individual line items
                        $categoryName = $pc->is_iou ? 'IOU Cash Advance' : 'General';
                        $description = $pc->extra_notes ?: '-';
                        $amount = number_format((float)$pc->total_amount, 2, '.', '');

                        fputcsv($file, [
                            $dateStr,
                            $voucherNo,
                            $userName,
                            $department,
                            $jobNo,
                            $customerStr,
                            $categoryName,
                            $description,
                            $amount,
                        ], ',', '"', "\\");
                    }
                }

                fclose($file);
            };

            return response()->stream($callback, 200, [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => "attachment; filename=\"$filename\"",
            ]);
        } elseif ($type === 'detailed') {
            // Updated to match the new Deal-based detailed report logic
            $dealQuery = Deal::query();
            if ($startDate && $endDate) {
                $dealQuery->whereBetween('close_date', [$startDate->startOfDay(), $endDate->endOfDay()]);
            } elseif ($startDate) {
                $dealQuery->where('close_date', '>=', $startDate->startOfDay());
            } elseif ($endDate) {
                $dealQuery->where('close_date', '<=', $endDate->endOfDay());
            }
            
            if ($isRestricted) {
                $dealQuery->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                      ->orWhereHas('teamMembers', function ($tm) use ($user) {
                          $tm->where('users.id', $user->id);
                      })
                      ->orWhereJsonContains('department_split', [['department' => $user->department]]);
                    
                    if ($user->role === 'HOD') {
                        $subordinateIds = \App\Models\User::where('supervisor_id', $user->id)->pluck('id');
                        if ($subordinateIds->isNotEmpty()) {
                            $q->orWhereIn('user_id', $subordinateIds);
                        }
                    }
                });
            }

            if ($department) {
                if ($department === 'SBU') {
                    $dealQuery->where(function($q) use ($sbuDepts) {
                        foreach ($sbuDepts as $dept) {
                            $q->orWhereJsonContains('department_split', [['department' => $dept]]);
                        }
                    });
                } elseif ($department === 'Sales') {
                    $dealQuery->where(function($q) use ($salesDepts) {
                        foreach ($salesDepts as $dept) {
                            $q->orWhereJsonContains('department_split', [['department' => $dept]]);
                        }
                    });
                } else {
                    $dealQuery->whereJsonContains('department_split', [['department' => $department]]);
                }
            }

            if ($reportType === 'pending') {
                $dealQuery->whereNotIn('stage', ['Closed Won', 'Rejected']);
            } elseif ($reportType === 'complete') {
                $dealQuery->where('stage', 'Closed Won');
            } elseif ($reportType === 'deadlines') {
                $dealQuery->whereNotNull('close_date')
                    ->where('close_date', '>=', now()->toDateString());
            }

            $data = $dealQuery->with(['owner', 'customer', 'estimates.items', 'estimates.thirdPartyCosts', 'estimates.invoices.items'])->get();

            $data->each(function($deal) use ($request, $user, $isRestricted) {
                $this->calculateDealSplits($deal, $request, $user, $isRestricted);
            });

            $filename = "detailed_report_" . now()->format('YmdHis') . ".csv";

            $columnsMap = [
                'inv_date' => [
                    'header' => 'Inv Date',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $invoice->date ?? 'N/A';
                    }
                ],
                'est_date' => [
                    'header' => 'Est Date',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $estimate->date ?? 'N/A';
                    }
                ],
                'close_date' => [
                    'header' => 'Close Date',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $deal->close_date ? \Carbon\Carbon::parse($deal->close_date)->format('Y-m-d') : 'N/A';
                    }
                ],
                'inv_no' => [
                    'header' => 'Inv No',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $invoice->invoice_number ?? 'N/A';
                    }
                ],
                'est_no' => [
                    'header' => 'Est No',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $estimate->reference_number ?? 'N/A';
                    }
                ],
                'job_no' => [
                    'header' => 'Job No',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $deal->job_number ?? 'N/A';
                    }
                ],
                'month_combined' => [
                    'header' => 'Invoiced Month/ Closing month',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return ($invoice && isset($invoice->date)) ? date('M Y', strtotime($invoice->date)) : ($deal->close_date ? date('M Y', strtotime($deal->close_date)) : 'N/A');
                    }
                ],
                'client' => [
                    'header' => 'Client Name',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $deal->customer->name ?? 'N/A';
                    }
                ],
                'tin' => [
                    'header' => 'TIN',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $deal->customer->customer_tax_number ?? 'N/A';
                    }
                ],
                'currency' => [
                    'header' => 'Currency',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $deal->currency ?? 'LKR';
                    }
                ],
                'brand' => [
                    'header' => 'Brand',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $estimate->brand_name ?? 'N/A';
                    }
                ],
                'description' => [
                    'header' => 'Description',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        if ($invoice && $estimate) {
                            $additionalInfo = null;
                            if ($estimate->additional_notes) {
                                $additionalInfo = $estimate->additional_notes;
                            } elseif ($estimate->heading) {
                                $additionalInfo = $estimate->heading;
                            }

                            if ($additionalInfo) {
                                return trim(html_entity_decode(strip_tags($additionalInfo), ENT_QUOTES, 'UTF-8'));
                            }
                        }

                        $desc = $item->description ?? $deal->title;
                        return trim(html_entity_decode(strip_tags($desc), ENT_QUOTES, 'UTF-8'));
                    }
                ],
                'amount' => [
                    'header' => 'Line Amount',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $item->amount ?? ($deal->revenue ?? 0);
                    }
                ],
                'sscl' => [
                    'header' => 'SSCL',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $item->sscl_amount ?? 0;
                    }
                ],
                'vat' => [
                    'header' => 'VAT',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $item->vat_amount ?? 0;
                    }
                ],
                'total' => [
                    'header' => 'Total Amount',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $item->total_with_vat ?? ($deal->revenue ?? 0);
                    }
                ],
                'con_confirmed' => [
                    'header' => 'Con Confirmed',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $deal->contribution ?? 0;
                    }
                ],
                'category' => [
                    'header' => 'Revenue Category',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $item->revenue_category ?? 'N/A';
                    }
                ],
                'department' => [
                    'header' => 'Department',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $item->department ?? ($deal->owner->department ?? 'N/A');
                    }
                ],
                'inputter' => [
                    'header' => 'Data Inputter',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $deal->owner->name ?? 'N/A';
                    }
                ],
                'stage' => [
                    'header' => 'Stages',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $deal->stage ?? 'N/A';
                    }
                ],
                'advance_status' => [
                    'header' => 'Advance payment Status',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $advanceStatus;
                    }
                ],
                'payment_status' => [
                    'header' => 'Payment Status',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return strtoupper($invoice->status ?? 'pending');
                    }
                ],
                'balance_due' => [
                    'header' => 'Balance Due',
                    'value' => function($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue) {
                        return $balanceDue;
                    }
                ],
            ];

            $selectedColumns = $request->input('columns');
            if ($selectedColumns) {
                $selectedKeys = explode(',', $selectedColumns);
                $activeColumns = [];
                foreach ($selectedKeys as $key) {
                    if (isset($columnsMap[$key])) {
                        $activeColumns[$key] = $columnsMap[$key];
                    }
                }
            } else {
                $activeColumns = $columnsMap;
            }

            $headers = [];
            foreach ($activeColumns as $key => $colData) {
                $headers[] = $colData['header'];
            }

            $callback = function () use ($data, $activeColumns, $headers) {
                $file = fopen('php://output', 'w');
                fputcsv($file, $headers);
                foreach ($data as $deal) {
                    $estimate = $deal->estimates->first();
                    $item = $this->prepareDetailedReportItem($deal);
                    $invoice = ($item->invoice && ($item->invoice->invoice_number ?? 'N/A') !== 'N/A') ? $item->invoice : null;

                    $total = $item->invoice->total_amount ?? ($deal->revenue ?? 0);
                    $balanceDue = ($invoice && ($invoice->status ?? '') === 'paid') ? 0 : (($invoice && ($invoice->status ?? '') === 'partial') ? $invoice->due_amount : $total);
                    $advanceStatus = ($estimate && ($estimate->advance_received_amount ?? 0) > 0) ? 'RECEIVED' : 'PENDING';

                    $row = [];
                    foreach ($activeColumns as $key => $colData) {
                        $row[] = $colData['value']($deal, $estimate, $invoice, $item, $advanceStatus, $balanceDue);
                    }
                    fputcsv($file, $row);
                }
                fclose($file);
            };
        } elseif ($type === 'estimates') {
            $query = Estimate::with('customer', 'deal.owner', 'user');

            if ($scope !== 'all') {
                if ($startDate && $endDate) {
                    $query->whereBetween('date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')]);
                } elseif ($startDate) {
                    $query->where('date', '>=', $startDate->format('Y-m-d'));
                } elseif ($endDate) {
                    $query->where('date', '<=', $endDate->format('Y-m-d'));
                }

                if ($customerName) {
                    $query->whereHas('customer', function ($q) use ($customerName) {
                        $q->where('name', 'LIKE', "%{$customerName}%");
                    });
                }

                if ($stageFilter) {
                    $query->whereHas('deal', function ($q) use ($stageFilter) {
                        $q->where('stage', $stageFilter);
                    });
                }

                if ($department) {
                    $query->whereHas('deal', function ($q) use ($department, $sbuDepts, $salesDepts) {
                        if ($department === 'SBU') {
                            $q->where(function($sq) use ($sbuDepts) {
                                foreach ($sbuDepts as $dept) {
                                    $sq->orWhereJsonContains('department_split', [['department' => $dept]]);
                                }
                            });
                        } elseif ($department === 'Sales') {
                            $q->where(function($sq) use ($salesDepts) {
                                foreach ($salesDepts as $dept) {
                                    $sq->orWhereJsonContains('department_split', [['department' => $dept]]);
                                }
                            });
                        } else {
                            $q->whereJsonContains('department_split', [['department' => $department]]);
                        }
                    });
                }

                if ($reportType === 'pending') {
                    $query->whereHas('deal', function ($dq) {
                        $dq->whereNotIn('stage', ['Closed Won', 'Rejected']);
                    });
                } elseif ($reportType === 'complete') {
                    $query->whereHas('deal', function ($dq) {
                        $dq->where('stage', 'Closed Won');
                    });
                } elseif ($reportType === 'deadlines') {
                    $query->whereHas('deal', function ($dq) {
                        $dq->whereNotNull('close_date')
                            ->where('close_date', '>=', now()->toDateString());
                    });
                }
            }

            if ($isRestricted) {
                $query->where(function ($q) use ($user) {
                    $q->whereHas('deal', function ($dq) use ($user) {
                        $dq->where(function ($sq) use ($user) {
                            $sq->where('user_id', $user->id)
                              ->orWhereHas('teamMembers', function ($tm) use ($user) {
                                  $tm->where('users.id', $user->id);
                              });
                            
                            if ($user->department) {
                                $sq->orWhereJsonContains('department_split', [['department' => $user->department]]);
                            }
                            
                            if ($user->role === 'HOD') {
                                $subordinateIds = \App\Models\User::where('supervisor_id', $user->id)->pluck('id');
                                if ($subordinateIds->isNotEmpty()) {
                                    $sq->orWhereIn('user_id', $subordinateIds);
                                }
                            }
                        });
                    })->orWhere('user_id', $user->id);
                });
            }

            $data = $query->orderBy('reference_number', 'asc')->get();
            $filename = ($scope === 'all' ? "all_estimates_export_" : "filtered_estimates_export_") . now()->format('YmdHis') . ".csv";
            $headers = [
                'ID', 'Reference #', 'Date', 'Customer Name', 'Linked Deal Title', 'Job Number', 
                'Brand Name', 'Currency', 'Total Amount', 'Status', 'Attention To', 'Designation', 
                'Heading', 'Advance Payment', 'Advance %', 'Advance Received Amount', 'Advance Status', 
                'Third Party Cost', 'Senior Manager', 'Place of Supply', 'Created By', 'Created At'
            ];

            $callback = function () use ($data, $headers) {
                $file = fopen('php://output', 'w');
                fputcsv($file, $headers);
                foreach ($data as $estimate) {
                    $advanceStatus = ($estimate->advance_received_amount > 0) ? 'RECEIVED' : 'PENDING';
                    fputcsv($file, [
                        $estimate->id,
                        $estimate->reference_number ?? 'N/A',
                        $estimate->date ? Carbon::parse($estimate->date)->format('Y-m-d') : 'N/A',
                        $estimate->customer->name ?? 'N/A',
                        $estimate->deal->title ?? 'N/A',
                        $estimate->deal->job_number ?? 'N/A',
                        $estimate->brand_name ?? 'N/A',
                        $estimate->currency ?? 'LKR',
                        $estimate->total_amount ?? 0,
                        strtoupper($estimate->status ?? 'PENDING'),
                        $estimate->attention_to ?? 'N/A',
                        $estimate->designation ?? 'N/A',
                        $estimate->heading ?? 'N/A',
                        $estimate->advance_payment ?? 0,
                        ($estimate->advance_percentage ?? 0) . '%',
                        $estimate->advance_received_amount ?? 0,
                        $advanceStatus,
                        $estimate->third_party_cost ?? 0,
                        $estimate->senior_manager ?? 'N/A',
                        $estimate->place_of_supply ?? 'N/A',
                        $estimate->user->name ?? ($estimate->deal->owner->name ?? 'N/A'),
                        $estimate->created_at ? $estimate->created_at->format('Y-m-d H:i:s') : 'N/A'
                    ]);
                }
                fclose($file);
            };
        } elseif ($type === 'invoices' || $type === 'proforma_invoices' || $type === 'proforma') {
            $isProformaTarget = ($type === 'proforma_invoices' || $type === 'proforma');
            $query = Invoice::with('customer', 'estimate.deal');

            if ($isProformaTarget) {
                $query->where('is_proforma', true);
            } else {
                $query->where(function($q) {
                    $q->where('is_proforma', false)->orWhereNull('is_proforma');
                });
            }

            if ($scope !== 'all') {
                if ($startDate && $endDate) {
                    $query->whereBetween('date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')]);
                } elseif ($startDate) {
                    $query->where('date', '>=', $startDate->format('Y-m-d'));
                } elseif ($endDate) {
                    $query->where('date', '<=', $endDate->format('Y-m-d'));
                }

                if ($customerName) {
                    $query->whereHas('customer', function ($q) use ($customerName) {
                        $q->where('name', 'LIKE', "%{$customerName}%");
                    });
                }

                if ($stageFilter) {
                    $query->whereHas('estimate.deal', function ($q) use ($stageFilter) {
                        $q->where('stage', $stageFilter);
                    });
                }

                if ($department) {
                    $query->whereHas('estimate.deal', function ($q) use ($department, $sbuDepts, $salesDepts) {
                        if ($department === 'SBU') {
                            $q->where(function($sq) use ($sbuDepts) {
                                foreach ($sbuDepts as $dept) {
                                    $sq->orWhereJsonContains('department_split', [['department' => $dept]]);
                                }
                            });
                        } elseif ($department === 'Sales') {
                            $q->where(function($sq) use ($salesDepts) {
                                foreach ($salesDepts as $dept) {
                                    $sq->orWhereJsonContains('department_split', [['department' => $dept]]);
                                }
                            });
                        } else {
                            $q->whereJsonContains('department_split', [['department' => $department]]);
                        }
                    });
                }

                if ($reportType === 'pending') {
                    $query->whereHas('estimate.deal', function ($dq) {
                        $dq->whereNotIn('stage', ['Closed Won', 'Rejected']);
                    });
                } elseif ($reportType === 'complete') {
                    $query->whereHas('estimate.deal', function ($dq) {
                        $dq->where('stage', 'Closed Won');
                    });
                } elseif ($reportType === 'deadlines') {
                    $query->whereHas('estimate.deal', function ($dq) {
                        $dq->whereNotNull('close_date')
                            ->where('close_date', '>=', now()->toDateString());
                    });
                }
            }

            if ($isRestricted) {
                $query->whereHas('estimate.deal', function ($q) use ($user) {
                    $q->where(function ($sq) use ($user) {
                        $sq->where('user_id', $user->id)
                            ->orWhereHas('teamMembers', function ($ssq) use ($user) {
                                $ssq->where('users.id', $user->id);
                            });
                        if ($user->department) {
                            $sq->orWhereJsonContains('department_split', [['department' => $user->department]]);
                        }
                        if ($user->role === 'HOD') {
                            $subordinateIds = \App\Models\User::where('supervisor_id', $user->id)->pluck('id');
                            if ($subordinateIds->isNotEmpty()) {
                                $sq->orWhereIn('user_id', $subordinateIds);
                            }
                        }
                    });
                });
            }

            if ($isProformaTarget) {
                $data = $query->orderBy('invoice_number', 'asc')->get();
            } else {
                $data = $query->orderBy('date', 'asc')->orderBy('id', 'asc')->get();
            }
            $prefix = $isProformaTarget ? 'proforma_invoices_' : 'invoices_';
            $filename = ($scope === 'all' ? "all_{$prefix}export_" : "filtered_{$prefix}export_") . now()->format('YmdHis') . ".csv";
            $headers = [
                'ID', 'Invoice #', 'Date', 'Due Date', 'Customer Name', 'Linked Deal Title', 'Job Number', 
                'Estimate Reference #', 'Brand Name', 'Currency', 'Total Amount', 'Status', 'Is Proforma', 
                'Attention To', 'Designation', 'Heading', 'Advance Payment', 'Advance Received Amount', 
                'Invoice Type', 'Senior Manager', 'Date of Delivery', 'Place of Supply', 'Created At'
            ];

            $callback = function () use ($data, $headers) {
                $file = fopen('php://output', 'w');
                fputcsv($file, $headers);
                foreach ($data as $invoice) {
                    fputcsv($file, [
                        $invoice->id,
                        $invoice->invoice_number ?? 'N/A',
                        $invoice->date ? Carbon::parse($invoice->date)->format('Y-m-d') : ($invoice->created_at ? $invoice->created_at->format('Y-m-d') : 'N/A'),
                        $invoice->due_date ? Carbon::parse($invoice->due_date)->format('Y-m-d') : 'N/A',
                        $invoice->customer->name ?? 'N/A',
                        $invoice->estimate->deal->title ?? 'N/A',
                        $invoice->estimate->deal->job_number ?? 'N/A',
                        $invoice->estimate->reference_number ?? 'N/A',
                        $invoice->brand_name ?? 'N/A',
                        $invoice->currency ?? 'LKR',
                        $invoice->total_amount ?? 0,
                        strtoupper($invoice->status ?? 'PENDING'),
                        $invoice->is_proforma ? 'Yes' : 'No',
                        $invoice->attention_to ?? 'N/A',
                        $invoice->designation ?? 'N/A',
                        $invoice->heading ?? 'N/A',
                        $invoice->advance_payment ?? 0,
                        $invoice->advance_received_amount ?? 0,
                        $invoice->invoice_type ?? 'N/A',
                        $invoice->senior_manager ?? 'N/A',
                        $invoice->date_of_delivery ?? 'N/A',
                        $invoice->place_of_supply ?? 'N/A',
                        $invoice->created_at ? $invoice->created_at->format('Y-m-d H:i:s') : 'N/A'
                    ]);
                }
                fclose($file);
            };
        } else {
            $query = Deal::with('customer', 'owner', 'estimates.items', 'estimates.thirdPartyCosts');

            if ($scope !== 'all') {
                if ($startDate && $endDate) {
                    $query->whereBetween('close_date', [$startDate->startOfDay(), $endDate->endOfDay()]);
                } elseif ($startDate) {
                    $query->where('close_date', '>=', $startDate->startOfDay());
                } elseif ($endDate) {
                    $query->where('close_date', '<=', $endDate->endOfDay());
                }

                if ($customerName) {
                    $query->whereHas('customer', function ($q) use ($customerName) {
                        $q->where('name', 'LIKE', "%{$customerName}%");
                    });
                }

                if ($stageFilter) {
                    $query->where('stage', $stageFilter);
                }

                if ($department) {
                    if ($department === 'SBU') {
                        $query->where(function($q) use ($sbuDepts) {
                            foreach ($sbuDepts as $dept) {
                                $q->orWhereJsonContains('department_split', [['department' => $dept]]);
                            }
                        });
                    } elseif ($department === 'Sales') {
                        $query->where(function($q) use ($salesDepts) {
                            foreach ($salesDepts as $dept) {
                                $q->orWhereJsonContains('department_split', [['department' => $dept]]);
                            }
                        });
                    } else {
                        $query->whereJsonContains('department_split', [['department' => $department]]);
                    }
                }

                if ($reportType === 'pending') {
                    $query->whereNotIn('stage', ['Closed Won', 'Rejected']);
                } elseif ($reportType === 'complete') {
                    $query->where('stage', 'Closed Won');
                } elseif ($reportType === 'deadlines') {
                    $query->whereNotNull('close_date')
                        ->where('close_date', '>=', now()->toDateString());
                }
            }

            if ($isRestricted) {
                $query->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                      ->orWhereHas('teamMembers', function ($tm) use ($user) {
                          $tm->where('users.id', $user->id);
                      });
                    
                    if ($user->department) {
                        $q->orWhereJsonContains('department_split', [['department' => $user->department]]);
                    }
                    
                    if ($user->role === 'HOD') {
                        $subordinateIds = \App\Models\User::where('supervisor_id', $user->id)->pluck('id');
                        if ($subordinateIds->isNotEmpty()) {
                            $q->orWhereIn('user_id', $subordinateIds);
                        }
                    }
                });
            }

            $data = $query->orderBy('created_at', 'asc')->get();

            $data->each(function($deal) use ($user, $isRestricted, $request) {
                $this->calculateDealSplits($deal, $request, $user, $isRestricted);
            });

            $filename = ($scope === 'all' ? "all_deals_export_" : "filtered_deals_export_") . now()->format('YmdHis') . ".csv";
            $headers = [
                'ID', 'Job Number', 'Title', 'Customer Name', 'Customer Email', 'Customer Phone', 
                'Owner / Inputter', 'Currency', 'Revenue', 'Contribution', 'Project Cost', 
                'Stage', 'Pipeline', 'Type', 'Priority', 'Winning %', 'Close Date', 
                'Rejection Reason', 'Senior Manager', 'Created At'
            ];

            $callback = function () use ($data, $headers) {
                $file = fopen('php://output', 'w');
                fputcsv($file, $headers);
                foreach ($data as $deal) {
                    fputcsv($file, [
                        $deal->id,
                        $deal->job_number ?? 'N/A',
                        $deal->title ?? 'N/A',
                        $deal->customer->name ?? $deal->customer_name ?? 'N/A',
                        $deal->customer->email ?? $deal->customer_email ?? 'N/A',
                        $deal->customer->phone ?? $deal->customer_phone ?? 'N/A',
                        $deal->owner->name ?? 'N/A',
                        $deal->currency ?? 'LKR',
                        $deal->revenue ?? 0,
                        $deal->contribution ?? 0,
                        $deal->project_cost ?? 0,
                        $deal->stage ?? 'N/A',
                        $deal->pipeline ?? 'N/A',
                        $deal->type ?? 'N/A',
                        $deal->priority ?? 'N/A',
                        ($deal->winning_percentage ?? $deal->probability ?? 0) . '%',
                        $deal->close_date ? \Carbon\Carbon::parse($deal->close_date)->format('Y-m-d') : 'N/A',
                        $deal->rejection_reason ?? 'N/A',
                        $deal->senior_manager ?? 'N/A',
                        $deal->created_at ? $deal->created_at->format('Y-m-d H:i:s') : 'N/A'
                    ]);
                }
                fclose($file);
            };
        }

        return response()->stream($callback, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ]);
    }
    private function calculateDealSplits(\App\Models\Deal $deal, Request $request, \App\Models\User $user, bool $isRestricted)
    {
        $estimate = $deal->estimates->first();
        if ($estimate) {
            $preTaxTotal = $estimate->items->sum(fn($item) => (float)$item->amount);
            $thirdPartyTotal = $estimate->thirdPartyCosts->sum('cost');
            if ($preTaxTotal > 0) {
                $deal->revenue = $preTaxTotal;
                $deal->contribution = $preTaxTotal - $thirdPartyTotal;
            }
        }

        $activeDept = $request->input('department') ?: null;
        if (!$activeDept && $isRestricted) $activeDept = $user->department;

        if ($activeDept && $deal->user_id !== $user->id) {
            $deptRevenue = 0;
            $deptContribution = 0;
            $splits = is_string($deal->department_split) ? json_decode($deal->department_split, true) : $deal->department_split;
            if (is_array($splits) && !empty($splits)) {
                foreach ($splits as $split) {
                    if (trim(strtolower($split['department'] ?? '')) === trim(strtolower($activeDept))) {
                        $revPercent = (float)($split['revenue_percentage'] ?? 0);
                        $conPercent = (float)($split['contribution_percentage'] ?? 0);
                        $deptRevenue += $revPercent > 0 ? ($deal->revenue * ($revPercent / 100)) : (float)($split['revenue_amount'] ?? 0);
                        $deptContribution += $conPercent > 0 ? ($deal->contribution * ($conPercent / 100)) : (float)($split['contribution_amount'] ?? 0);
                    }
                }
            }
            $deal->revenue = $deptRevenue;
            $deal->contribution = $deptContribution;
        }
    }

    private function prepareDetailedReportItem($deal)
    {
        $estimate = $deal->estimates->first();
        $invoice = $estimate ? $estimate->invoices->where('is_proforma', false)->first() : null;
        
        if ($invoice && $invoice->items->isNotEmpty()) {
            $firstItem = $invoice->items->first();
            
            $item = new \stdClass();
            $item->description = $firstItem->description ?? $deal->title;
            $item->amount = $invoice->items->sum('amount');
            $item->sscl_amount = $invoice->items->sum('sscl_amount');
            $item->vat_amount = $invoice->items->sum('vat_amount');
            $item->total_with_vat = $invoice->items->sum('total_with_vat');
            $item->revenue_category = $firstItem->revenue_category ?? 'N/A';
            $item->department = $firstItem->department ?? ($deal->owner->department ?? 'N/A');
            $item->invoice = $invoice;
        } elseif ($estimate && $estimate->items->isNotEmpty()) {
            $firstItem = $estimate->items->first();
            
            $item = new \stdClass();
            $item->description = $firstItem->description ?? $deal->title;
            $item->amount = $estimate->items->sum('amount');
            $item->sscl_amount = $estimate->items->sum('sscl_amount');
            $item->vat_amount = $estimate->items->sum('vat_amount');
            $item->total_with_vat = $estimate->items->sum('total_with_vat');
            $item->revenue_category = $firstItem->revenue_category ?? 'N/A';
            $item->department = $firstItem->department ?? ($deal->owner->department ?? 'N/A');
            
            $dummyInvoice = new \stdClass();
            $dummyInvoice->date = 'N/A';
            $dummyInvoice->invoice_number = 'N/A';
            $dummyInvoice->status = 'pending';
            $dummyInvoice->total_amount = $item->total_with_vat;
            $dummyInvoice->customer = $deal->customer;
            
            $item->invoice = $dummyInvoice;
        } else {
            $item = new \stdClass();
            $item->description = $deal->title;
            $item->amount = $deal->revenue ?? 0;
            $item->sscl_amount = 0;
            $item->vat_amount = 0;
            $item->total_with_vat = $deal->revenue ?? 0;
            $item->revenue_category = 'N/A';
            $item->department = $deal->owner->department ?? 'N/A';

            $dummyInvoice = new \stdClass();
            $dummyInvoice->date = $deal->created_at ? $deal->created_at->format('Y-m-d') : now()->format('Y-m-d');
            $dummyInvoice->invoice_number = 'N/A';
            $dummyInvoice->status = 'pending';
            $dummyInvoice->total_amount = $deal->revenue ?? 0;
            $dummyInvoice->customer = $deal->customer;

            $item->invoice = $dummyInvoice;
        }

        return $item;
    }
}
