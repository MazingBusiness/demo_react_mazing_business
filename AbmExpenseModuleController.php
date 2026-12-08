<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ImprestRequest;
use App\Models\LogisticsExpense;
use App\Models\OtherExpense;
use App\Models\CreditExpense;
use App\Models\ExpensePaidHistory;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\EmployeeSalaryMaster;
use App\Models\EmployeeMonthlySalary;
use App\Models\EmployeeAdvance;
use App\Models\EmployeeImprestBankAccount;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;


use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AbmExpenseModuleController extends Controller
{
    public function creditExpenses(Request $request)
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'month' => ['nullable', 'date_format:Y-m'],
            'status' => ['nullable', 'in:all,paid,unpaid,partial_paid'],
        ]);

        $paidSubquery = '(SELECT COALESCE(SUM(eph.amount), 0) FROM expense_paid_histories eph WHERE eph.expense_id = credit_expenses.id AND eph.type = "credit")';
        $currentMonth = now('Asia/Kolkata')->format('Y-m');
        $selectedMonth = $validated['month'] ?? $currentMonth;
        $query = CreditExpense::query()
            ->with(['branch', 'paidHistories'])
            ->select('credit_expenses.*')
            ->selectRaw($paidSubquery . ' AS paid_total');

        if (!empty($validated['search'])) {
            $search = trim($validated['search']);
            $query->where(function ($q) use ($search) {
                $q->where('credit_expenses.name', 'like', "%{$search}%")
                    ->orWhereHas('branch', fn ($branch) => $branch->where('name', 'like', "%{$search}%"));
                if (ctype_digit($search)) {
                    $q->orWhere('credit_expenses.id', (int) $search)
                        ->orWhere('credit_expenses.branch_id', (int) $search);
                }
            });
        }

        $query->where('credit_expenses.month', 'like', $selectedMonth . '%');

        $status = $validated['status'] ?? null;
        if ($status === 'paid') {
            $query->whereRaw($paidSubquery . ' >= credit_expenses.amount');
        } elseif ($status === 'unpaid') {
            $query->whereRaw($paidSubquery . ' <= 0')->whereRaw($paidSubquery . ' < credit_expenses.amount');
        } elseif ($status === 'partial_paid') {
            $query->whereRaw($paidSubquery . ' > 0')->whereRaw($paidSubquery . ' < credit_expenses.amount');
        } elseif ($status !== 'all') {
            $query->whereRaw($paidSubquery . ' < credit_expenses.amount');
        }

        $creditExpenses = $query->orderByDesc('credit_expenses.month')->orderByDesc('credit_expenses.id')
            ->paginate(20)->withQueryString();

        $branches = Warehouse::where('other_exp_active', 1)->orderBy('name')->get();
        $creditExpenseExportMonth = $selectedMonth;
        $creditExpenseCompanyNames = collect(['Ace Tools Pvt Ltd', 'HATIMI EXIM', 'BMI EXIM']);

        return view('backend.statement.creditExpenseListing', compact(
            'creditExpenses', 'branches', 'creditExpenseExportMonth', 'creditExpenseCompanyNames'
        ));
    }

    public function storeCreditExpense(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'branch_id' => ['required', 'integer', 'exists:warehouses,id'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'month' => ['required', 'date_format:Y-m'],
            'attachment' => ['nullable', 'file', 'mimes:png,jpeg,jpg,pdf,doc,docx,csv,xls,xlsx', 'max:10240'],
        ]);

        $attachmentPath = null;
        if ($request->hasFile('attachment')) {
            $directory = public_path('expense');
            File::ensureDirectoryExists($directory, 0755, true);
            $fileName = Str::uuid()->toString() . '.' . strtolower($request->file('attachment')->getClientOriginalExtension());
            $request->file('attachment')->move($directory, $fileName);
            $attachmentPath = '/public/expense/' . $fileName;
        }

        CreditExpense::create([
            'name' => trim($validated['name']),
            'branch_id' => $validated['branch_id'],
            'amount' => $validated['amount'],
            'month' => $validated['month'] . '-01',
            'attachment' => $attachmentPath,
        ]);

        return back()->with('success', 'Credit expense created successfully.');
    }

    public function updateCreditExpensePaidAmount(Request $request, CreditExpense $creditExpense)
    {
        $validated = $request->validate(['paid_amount' => ['required', 'numeric', 'gt:0']]);
        $paymentAmount = (float) $validated['paid_amount'];

        $result = DB::transaction(function () use ($creditExpense, $paymentAmount) {
            $locked = CreditExpense::query()->lockForUpdate()->findOrFail($creditExpense->id);
            $paid = (float) ExpensePaidHistory::where('expense_id', $locked->id)->where('type', 'credit')->sum('amount');
            $remaining = max(0, (float) $locked->amount - $paid);
            if ($paymentAmount > $remaining) return false;

            ExpensePaidHistory::create([
                'expense_id' => $locked->id,
                'type' => 'credit',
                'amount' => $paymentAmount,
            ]);
            return true;
        });

        return $result
            ? back()->with('success', 'Credit expense paid amount updated successfully.')
            : back()->withErrors(['paid_amount' => 'Payment amount cannot exceed the remaining pending amount.']);
    }

    public function exportCreditExpenses(Request $request)
    {
        $data = $request->validate([
            'credit_expense_company' => ['required', 'string', 'in:Ace Tools Pvt Ltd,HATIMI EXIM,BMI EXIM'],
            'credit_expense_month' => ['required', 'date_format:Y-m'],
        ]);
        $companySettings = [
            'Ace Tools Pvt Ltd' => ['branch_ids' => [1, 2, 6], 'debit_account' => '235605001202'],
            'HATIMI EXIM' => ['branch_ids' => [7], 'debit_account' => '82805002818'],
            'BMI EXIM' => ['branch_ids' => [8], 'debit_account' => '82805002906'],
        ];
        $month = $data['credit_expense_month'];
        $settings = $companySettings[$data['credit_expense_company']];
        $expenses = CreditExpense::with('branch')
            ->whereIn('branch_id', $settings['branch_ids'])
            ->where('month', 'like', $month . '%')
            ->orderBy('id')->get();

        return response()->streamDownload(function () use ($expenses, $settings) {
            $output = fopen('php://output', 'w');
            fputcsv($output, [
                'PYMT_PROD_TYPE_CODE', 'PYMT_MODE', 'DEBIT_ACC_NO', 'BNF_NAME',
                'BENE_ACC_NO', 'BENE_IFSC', 'AMOUNT', 'PYMT_DATE', 'REMARK',
            ]);
            foreach ($expenses as $expense) {
                $paid = (float) $expense->paidHistories->sum('amount');
                $pending = max(0, (float) $expense->amount - $paid);
                fputcsv($output, [
                    'PAB_VENDOR',
                    'NEFT',
                    "'" . $settings['debit_account'],
                    $expense->name ?: '',
                    '',
                    '',
                    number_format($pending, 2, '.', ''),
                    optional($expense->month)->format('d-m-Y') ?: '',
                    'CREDIT',
                ]);
            }
            fclose($output);
        }, 'Credit_Expense_' . $month . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Import the current IST month's holidays across WB, DL and MH.
     * Optional year/month query parameters allow manual backfills.
     */
    public function holydayMonthWise(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);
        $today = now('Asia/Kolkata');
        $year = (int) ($validated['year'] ?? $today->year);
        $month = (int) ($validated['month'] ?? $today->month);
        $apiKey = config('services.calendarific.key') ?: env('CALENDERIFIC_API_KEY');

        if (!$apiKey) {
            return response()->json([
                'success' => false,
                'message' => 'Configure CALENDARIFIC_API_KEY before importing holidays.',
            ], 500);
        }

        $stateNames = ['wb' => 'West Bengal', 'dl' => 'Delhi', 'mh' => 'Maharashtra'];
        $holidays = [];
        $currentState = null;

        try {
            // Fetch and validate all states before changing the database.
            foreach ($stateNames as $stateCode => $stateName) {
                $currentState = $stateCode;
                $response = \Illuminate\Support\Facades\Http::acceptJson()
                    ->withOptions(['connect_timeout' => 10])
                    ->timeout(30)
                    ->get('https://calendarific.com/api/v2/holidays', [
                        'api_key' => $apiKey,
                        'country' => 'IN',
                        'year' => $year,
                        'month' => $month,
                        'location' => 'in-' . $stateCode,
                        'type' => 'national,local,religious,observance',
                    ]);

                $body = $response->json();
                if (!$response->successful() || (int) data_get($body, 'meta.code') !== 200
                    || !is_array(data_get($body, 'response.holidays'))) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Calendarific did not return a valid holiday list. No holidays were saved.',
                        'state' => $stateCode,
                        'upstream_status' => $response->status(),
                        'api_code' => data_get($body, 'meta.code'),
                    ], 502);
                }

                foreach ($body['response']['holidays'] as $holiday) {
                    $name = trim((string) ($holiday['name'] ?? ''));
                    $dateParts = data_get($holiday, 'date.datetime', []);
                    $dateYear = (int) ($dateParts['year'] ?? 0);
                    $dateMonth = (int) ($dateParts['month'] ?? 0);
                    $day = (int) ($dateParts['day'] ?? 0);
                    if ($name === '' || mb_strlen($name) > 255
                        || !checkdate($dateMonth, $day, $dateYear)
                        || $dateYear !== $year || $dateMonth !== $month) {
                        throw new \UnexpectedValueException('Invalid holiday name or date in API response.');
                    }

                    $date = sprintf('%04d-%02d-%02d', $dateYear, $dateMonth, $day);
                    $key = $date . '|' . mb_strtolower($name);
                    if (!isset($holidays[$key])) {
                        $holidays[$key] = [
                            'holiday_date' => $date,
                            'name' => $name,
                            'description' => $holiday['description'] ?? null,
                            'country_code' => 'IN',
                            'country_name' => 'India',
                            'holiday_types' => [],
                            'primary_type' => isset($holiday['primary_type'])
                                ? mb_substr($holiday['primary_type'], 0, 100) : null,
                            'source' => 'calendarific',
                            '_states' => [],
                        ];
                    }
                    $holidays[$key]['_states'][$stateCode] = $stateName;
                    $types = $holiday['type'] ?? [];
                    if (!is_array($types)) {
                        throw new \UnexpectedValueException('Invalid holiday types in API response.');
                    }
                    $holidays[$key]['holiday_types'] = array_values(array_unique(array_merge(
                        $holidays[$key]['holiday_types'],
                        array_filter($types, 'is_string')
                    )));
                }
            }
        } catch (\Throwable $exception) {
            // HTTP exception messages can contain the API key; do not log the URL.
            \Log::error('Calendarific holiday fetch failed.', [
                'state' => $currentState,
                'exception_class' => get_class($exception),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Unable to fetch holidays. No holidays were saved.',
                'state' => $currentState,
            ], 502);
        }

        // Serialize imports for this month on the MySQL server, including empty tables.
        $connection = (new \App\Models\Holyday())->getConnection();
        $lockName = 'holiday-import-' . $year . '-' . $month;
        $locked = false;

        try {
            $lock = $connection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName]);
            $locked = (int) $lock->acquired === 1;
            if (!$locked) {
                return response()->json([
                    'success' => false,
                    'message' => 'An import for this month is already running. Try again later.',
                ], 409);
            }

            $counts = $connection->transaction(function () use ($holidays) {
                $inserted = 0;
                $updated = 0;
                foreach ($holidays as $attributes) {
                    $states = $attributes['_states'];
                    unset($attributes['_states']);
                    $attributes['state_code'] = implode(',', array_keys($states));
                    $attributes['states'] = implode(', ', array_values($states));
                    $attributes['locations'] = $attributes['states'];

                    $record = \App\Models\Holyday::where('holiday_date', $attributes['holiday_date'])
                        ->where('name', $attributes['name'])
                        ->where('country_code', 'IN')
                        ->first();

                    if (!$record) {
                        $record = new \App\Models\Holyday();
                        // Observances are not automatically attendance days off.
                        $record->is_attendance_off = false;
                        $record->status = true;
                        $inserted++;
                    } else {
                        // Preserve manually configured attendance-off and status flags.
                        $updated++;
                    }

                    $record->fill($attributes);
                    $record->save();
                }
                return compact('inserted', 'updated');
            });

            return response()->json([
                'success' => true,
                'message' => 'Holidays imported successfully.',
                'year' => $year,
                'month' => $month,
                'states' => array_keys($stateNames),
                'unique_holidays' => count($holidays),
                'inserted' => $counts['inserted'],
                'updated' => $counts['updated'],
            ]);
        } catch (\Throwable $exception) {
            report($exception);
            return response()->json([
                'success' => false,
                'message' => 'Unable to save holidays. Database changes were rolled back; check the server log.',
            ], 500);
        } finally {
            if ($locked) {
                $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
            }
        }
    }

    /**
     * Fill missing staff attendance for today's IST date.
     */
    public function checkAttendance(): JsonResponse
    {
        $today = now('Asia/Kolkata')->toDateString();
        $warehouseStates = [1 => 'wb', 2 => 'dl', 6 => 'mh'];

        try {
            $counts = DB::transaction(function () use ($today, $warehouseStates) {
                $counts = [
                    'staff_checked' => 0,
                    'absent_inserted' => 0,
                    'holiday_inserted' => 0,
                    'existing_skipped' => 0,
                    'unmapped_warehouse_skipped' => 0,
                    'missing_user_id_skipped' => 0,
                ];

                $holidayStates = [];
                $stateCodes = DB::table('holidays')
                    ->where('holiday_date', $today)
                    ->pluck('state_code');
                foreach ($stateCodes as $codes) {
                    // Match exact codes in values such as "wb,dl,mh".
                    foreach (explode(',', strtolower((string) $codes)) as $code) {
                        $code = trim($code);
                        if (strpos($code, 'in-') === 0) {
                            $code = substr($code, 3);
                        }
                        $holidayStates[$code] = true;
                    }
                }

                $employeeUserIds = Employee::pluck('user_id', 'id');

                // Lock employees in a consistent order to serialize repeated checks.
                Employee::query()
                    ->select('id', 'user_id', 'superior_id', 'warehouse')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->chunkById(200, function ($employees) use ($today, $warehouseStates, $holidayStates, $employeeUserIds, &$counts) {
                        foreach ($employees as $employee) {
                            $counts['staff_checked']++;
                            $state = $warehouseStates[(int) $employee->warehouse] ?? null;
                            if ($state === null) {
                                $counts['unmapped_warehouse_skipped']++;
                                continue;
                            }

                            // Any existing entry wins, including a present punch on a holiday.
                            $existing = DB::table('attendances')
                                ->where('emp_id', $employee->id)
                                ->where('attendance_date', $today)
                                ->lockForUpdate()
                                ->first(['id']);
                            if ($existing) {
                                $counts['existing_skipped']++;
                                continue;
                            }

                            $status = isset($holidayStates[$state]) ? 'holiday' : 'absent';
                            $userId = $employee->user_id ?: $employeeUserIds->get($employee->superior_id);
                            if (!$userId) {
                                $counts['missing_user_id_skipped']++;
                                continue;
                            }

                            $timestamp = now('Asia/Kolkata')->format('Y-m-d H:i:s');
                            DB::table('attendances')->insert([
                                'user_id' => $userId,
                                'emp_id' => $employee->id,
                                'attendance_date' => $today,
                                'punch_time' => null,
                                'lattidue' => null,
                                'longitude' => null,
                                'status' => $status,
                                'punch_source' => 'system',
                                'created_at' => $timestamp,
                                'updated_at' => $timestamp,
                            ]);
                            $counts[$status . '_inserted']++;
                        }
                    });

                return $counts;
            });

            return response()->json([
                'success' => true,
                'message' => 'Employee attendance checked successfully.',
                'attendance_date' => $today,
                'data' => $counts,
            ]);
        } catch (\Throwable $exception) {
            $reference = (string) \Illuminate\Support\Str::uuid();
            \Log::error('Staff attendance check failed.', [
                'reference' => $reference,
                'exception' => $exception,
            ]);

            $message = 'Unable to check attendance. Check the server log using the error reference.';
            $driverCode = null;
            $sqlState = null;
            if ($exception instanceof \Illuminate\Database\QueryException) {
                $driverCode = (int) ($exception->errorInfo[1] ?? 0);
                $sqlState = (string) ($exception->errorInfo[0] ?? '');
                if ($driverCode === 1265 || $driverCode === 1406) {
                    $message = 'A value does not fit the attendance column definition. Check that status allows absent and holiday, and punch_source allows system.';
                } elseif ($driverCode === 1054) {
                    $message = 'A required database column is missing. Check users.user_type, users.warehouse_id, holidays.holiday_date, holidays.state_code and the attendance columns.';
                } elseif ($driverCode === 1146) {
                    $message = 'A required table is missing. Check users, holidays and attendances in the configured database.';
                } elseif ($driverCode === 1048 || $driverCode === 1364) {
                    $message = 'A required attendance column has no value. Check required fields; punch_time, lattidue and longitude must allow NULL for absence and holiday entries.';
                } elseif ($driverCode === 1452) {
                    $message = 'The attendance user_id violates a foreign key. Check which user table attendances references.';
                } elseif ($driverCode === 1062) {
                    $message = 'The attendance insert conflicts with an existing unique key. Check attendance unique indexes and concurrent submissions.';
                } elseif ($driverCode === 1205 || $driverCode === 1213) {
                    $message = 'The attendance check encountered a database lock conflict. Try again after other attendance requests finish.';
                }
            }

            return response()->json([
                'success' => false,
                'message' => $message,
                'rolled_back' => true,
                'database_error_code' => $driverCode,
                'sql_state' => $sqlState,
                'error_reference' => $reference,
            ], 500);
        }
    }

    public function expenseeDashboard()
    {
        $imprestQuery = ImprestRequest::query()->where('pending_amount', '>', 0);
        $logisticsQuery = LogisticsExpense::query()->where('pending_amount', '>', 0);
        $othersExpensesQuery = OtherExpense::query()->where('pending_amount', '>', 0);

        if (Schema::hasColumn('imprest_requests', 'status')) {
            $imprestQuery->where(function ($query) {
                $query->whereNull('status')->orWhere('status', '!=', 'force_closed');
            });
        }

        if (Schema::hasColumn('logistics_expenses', 'status')) {
            $logisticsQuery->where(function ($query) {
                $query->whereNull('status')->orWhere('status', '!=', 'force_closed');
            });
        }

        if (Schema::hasColumn('other_expenses', 'status')) {
            $othersExpensesQuery->where(function ($query) {
                $query->whereNull('status')->orWhere('status', '!=', 'force_closed');
            });
        }

        $imprestPendingAmount = (float) $imprestQuery->sum('pending_amount');
        $logisticsPendingAmount = (float) $logisticsQuery->sum('pending_amount');
        $othersExpensesPendingAmount = (float) $othersExpensesQuery->sum('pending_amount');

        return view('backend.statement.expensesDashboard', compact(
            'imprestPendingAmount',
            'logisticsPendingAmount',
            'othersExpensesPendingAmount'
        ));
    }

    private function otherExpenseOptions(): array
    {
        $response = $this->mazingLogisticsApi('GET', '/api/chart-of-account-and-vendor-list');
        $body = $response->getData(true);
        if ($response->getStatusCode() >= 400 || empty($body['success'])
            || !is_array($body['data']['chartOfAccounts'] ?? null)
            || !is_array($body['data']['vendorList'] ?? null)
            || !is_array($body['data']['zohoTax'] ?? null)) {
            return ['success' => false, 'message' => $body['message'] ?? 'Unable to load expense accounts and vendors from Mazing.'];
        }
        return $body;
    }

    public function verifyOtherExpenseGst(Request $request): JsonResponse
    {
        $validated = $request->validate(['gst_no' => ['required', 'string', 'size:15']]);
        $key = config('services.appyflow.key') ?: env('GST_API_KEY');
        if (!$key) {
            return response()->json(['success' => false, 'message' => 'GST verification is not configured.'], 503);
        }
        try {
            $gst = strtoupper(trim($validated['gst_no']));
            $response = Http::acceptJson()->timeout(30)->post('https://appyflow.in/api/verifyGST', [
                'key_secret' => $key, 'gstNo' => $gst,
            ]);
            $info = $response->json('taxpayerInfo') ?: [];
            $valid = $response->successful() && strtoupper((string) ($info['gstin'] ?? '')) === $gst
                && strtolower((string) ($info['sts'] ?? '')) === 'active';
            return response()->json(['success' => $valid, 'message' => $valid ? 'Valid GST' : 'Invalid or inactive GST'], $valid ? 200 : 422);
        } catch (\Throwable $exception) {
            return response()->json(['success' => false, 'message' => 'Unable to verify GST.'], 502);
        }
    }

    public function submitOthersExpenseRequest(Request $request)
    {
        $validated = $request->validate([
            'expense_date' => ['required', 'date'],
            'expense_type' => ['required', 'in:normal,bill'],
            'expense_head_id' => ['required', 'string', 'max:100'],
            'expense_head_text' => ['nullable', 'string', 'max:255'],
            'expense_text' => ['nullable', 'string', 'max:1000'],
            'branch_id' => ['required', 'integer'],
            'vendor_id' => ['nullable', 'required_if:expense_type,bill', 'string', 'max:100'],
            'vendor_name' => ['nullable', 'required_if:expense_type,bill', 'string', 'max:255'],
            'bank_account_number' => ['nullable', 'string', 'max:50'],
            'ifsc_code' => ['nullable', 'string', 'max:20'],
            'gst_no' => ['nullable', 'required_if:expense_type,bill', 'string', 'max:20'],
            'gst_tax' => ['nullable', 'required_if:expense_type,bill', 'string', 'max:100'],
            'hsn_code' => ['nullable', 'required_if:expense_type,bill', 'string', 'max:50'],
            'bill_id' => ['nullable', 'required_if:expense_type,bill', 'string', 'max:255'],
            'bill_text' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
            'remarks' => ['nullable', 'string'],
        ]);

        $user = $request->user();
        $warehouse = $user
            ? Warehouse::whereKey($validated['branch_id'])->where('other_exp_active', 1)->first()
            : null;

        if (!$user || !$warehouse) {
            return redirect()->route('admin.otherExpenseList')->with('other_expense_error', true)->withInput()->with('error', 'Your active warehouse information is missing.');
        }

        $sourceBankAccounts = [
            1 => '235605001202',
            2 => '235605001202',
            6 => '235605001202',
            7 => '82805002818',
            8 => '82805002906',
        ];
        $sourceBankAccount = $sourceBankAccounts[(int) $warehouse->id] ?? null;
        $skipZohoCreation = in_array((int) $warehouse->id, [7, 8], true);

        if (!$sourceBankAccount) {
            return redirect()->route('admin.otherExpenseList')->with('other_expense_error', true)
                ->withInput()->with('error', 'No source bank account is configured for the selected branch.');
        }

        $validated['bank_account_number'] = trim((string) ($validated['bank_account_number'] ?? '')) ?: null;
        $validated['ifsc_code'] = strtoupper(preg_replace(
            '/\s+/',
            '',
            trim((string) ($validated['ifsc_code'] ?? ''))
        )) ?: null;

        $options = $this->otherExpenseOptions();
        if (!$options['success']) {
            return redirect()->route('admin.otherExpenseList')->with('other_expense_error', true)->withInput()->with('error', $options['message']);
        }
        $account = collect($options['data']['chartOfAccounts'])->first(function ($account) use ($validated) {
            return (string) ($account['account_id'] ?? '') === (string) $validated['expense_head_id'];
        });
        if (!$account) {
            return redirect()->route('admin.otherExpenseList')->with('other_expense_error', true)->withInput()->with('error', 'Please select an active expense account from Mazing.');
        }
        $vendor = null;
        if ($validated['expense_type'] === 'bill') {
            $remoteVendor = collect($options['data']['vendorList'])->first(function ($vendor) use ($validated) {
                return (string) ($vendor['id'] ?? '') === (string) ($validated['vendor_id'] ?? '');
            });
            if ($remoteVendor && !empty($remoteVendor['zoho_vendor_id'])) {
                $vendor = (object) $remoteVendor;
                $validated['vendor_name'] = $vendor->contact_name;

                if ($validated['bank_account_number'] && $validated['ifsc_code']) {
                    $vendorUpdateResponse = $this->mazingLogisticsApi(
                        'POST',
                        '/api/update-other-expense-vendor-bank-details',
                        [
                            'vendor_id' => (string) $vendor->id,
                            'bank_account_number' => $validated['bank_account_number'],
                            'ifsc_code' => $validated['ifsc_code'],
                        ]
                    );
                    $vendorUpdateBody = $vendorUpdateResponse->getData(true);

                    if ($vendorUpdateResponse->getStatusCode() >= 400 || empty($vendorUpdateBody['success'])) {
                        return redirect()->route('admin.otherExpenseList')
                            ->with('other_expense_error', true)
                            ->withInput()
                            ->with('error', $vendorUpdateBody['message'] ?? 'Unable to update the selected vendor bank details.');
                    }
                } else {
                    $validated['bank_account_number'] = $validated['bank_account_number']
                        ?: (trim((string) ($vendor->bank_account_number ?? '')) ?: null);
                    $validated['ifsc_code'] = $validated['ifsc_code']
                        ?: (strtoupper(preg_replace(
                            '/\s+/',
                            '',
                            trim((string) ($vendor->ifsc_code ?? ''))
                        )) ?: null);
                }
                $validated['gst_no'] = strtoupper(trim((string) $validated['gst_no']));
                if (strtoupper(trim((string) ($vendor->gst_no ?? ''))) !== $validated['gst_no']) {
                    return redirect()->route('admin.otherExpenseList')->with('other_expense_error', true)->withInput()->with('error', 'GST number does not match the selected Mazing vendor.');
                }
            }
            $tax = collect($options['data']['zohoTax'])->first(function ($tax) use ($validated) {
                return (string) ($tax['tax_id'] ?? '') === (string) ($validated['gst_tax'] ?? '');
            });
            if (!$tax) {
                return redirect()->route('admin.otherExpenseList')->with('other_expense_error', true)->withInput()->with('error', 'Please select an active GST tax from Mazing.');
            }
        }
        if (!$skipZohoCreation && empty($warehouse->zoho_branch_id)) {
            return redirect()->route('admin.otherExpenseList')->with('other_expense_error', true)->withInput()->with('error', 'The selected warehouse has no Zoho branch configured.');
        }
        if ($validated['expense_type'] === 'normal') {
            foreach (['vendor_id', 'vendor_name', 'gst_no', 'gst_tax', 'hsn_code', 'bill_id', 'bill_text'] as $field) {
                $validated[$field] = null;
            }
        }
        $validated['expense_head_text'] = $account['account_name'];

        if ($validated['expense_type'] === 'bill' && !$vendor) {
            return redirect()->route('admin.otherExpenseList')->with('other_expense_error', true)->withInput()->with('error', 'Please select a valid vendor for bill expenses.');
        }

        $attachment = $request->file('attachment');
        $billNumber = trim((string) ($validated['bill_id'] ?? ''));
        $expenseHeadText = trim((string) ($validated['expense_head_text'] ?? ''));
        $expenseText = trim((string) ($validated['expense_text'] ?? ''));
        $billText = trim((string) ($validated['bill_text'] ?? $billNumber));
        if ($expenseText === '') {
            $expenseText = trim((string) ($validated['remarks'] ?? ''));
        }
        $zohoPayload = [
            'account_id' => $validated['expense_head_id'],
            'date' => $validated['expense_date'],
            'amount' => $validated['amount'],
            'location_id' => $warehouse->zoho_branch_id,
            'paid_through_account_id' => $user->zoho_imprest_account_id ?? null,
            'description' => $validated['remarks'] ?? '',
            'vendor_id' => optional($vendor)->zoho_vendor_id,
            'zoho_vendor_id' => optional($vendor)->zoho_vendor_id,
            'receipt' => $attachment,
            'bill_expenses' => $validated['expense_type'] === 'bill' ? 1 : 0,
            'vendor_name' => $validated['vendor_name'] ?? optional($vendor)->contact_name,
            'gst_no' => $validated['gst_no'] ?? optional($vendor)->gst_no,
            'gst_tax' => $validated['gst_tax'] ?? '',
            'hsn_code' => $validated['hsn_code'] ?? '',
            'bill_number' => $billNumber,
            'source_of_supply' => '',
            'destination_of_supply' => '',
            'is_billable' => false,
        ];

        $submissionStage = 'contacting Mazing for Zoho expense creation';
        $zohoCreated = false;
        $zohoResult = [];

        try {
            if (!$skipZohoCreation) {
                $mazingToken = trim((string) (
                    config('services.mazing.token')
                    ?: env('MAZING_API_TOKEN')
                    ?: env('REMOTE_ABM_TOKEN_TWO', '')
                ));
                if ($mazingToken === '') {
                    return redirect()->route('admin.otherExpenseList')
                        ->with('other_expense_error', true)->withInput()
                        ->with('error', 'Mazing API access is not configured on ABM.');
                }

                $mazingClient = Http::withOptions(['connect_timeout' => 10])
                    ->withToken($mazingToken)->acceptJson()->timeout(120)->asMultipart();
                $mazingReceiptHandle = null;
                try {
                    if ($attachment) {
                        $mazingReceiptHandle = fopen($attachment->getRealPath(), 'r');
                        if ($mazingReceiptHandle === false) {
                            throw new \RuntimeException('Unable to read the expense attachment.');
                        }
                        $mazingClient = $mazingClient->attach(
                            'receipt',
                            $mazingReceiptHandle,
                            $attachment->getClientOriginalName()
                        );
                    }
                    $mazingResponse = $mazingClient->post(
                        'https://mazingbusiness.com/mazing_laravel/api/create-other-expense',
                        collect($zohoPayload)->except('receipt')->all()
                    );
                } finally {
                    if (is_resource($mazingReceiptHandle)) {
                        fclose($mazingReceiptHandle);
                    }
                }

                $zohoResult = $mazingResponse->json() ?: [];

                if (!$mazingResponse->successful() || empty($zohoResult['success'])) {
                    $message = $zohoResult['message'] ?? null;
                    if (!$message && !empty($zohoResult['errors'])) {
                        $message = collect($zohoResult['errors'])->flatten()->implode(' ');
                    }
                    return redirect()->route('admin.otherExpenseList')
                        ->with('other_expense_error', true)->withInput()
                        ->with('error', $message ?: 'Mazing could not create the Zoho expense.');
                }

                $zohoCreated = true;
            }

            $apiPayload = [
                'branch_id' => $warehouse->id,
                'expense_date' => $validated['expense_date'],
                'expense_type' => $validated['expense_type'],
                'expense_head_id' => $validated['expense_head_id'],
                'expense_head_text' => $expenseHeadText ?: null,
                'expense_id' => $zohoResult['expense_id'] ?? null,
                'expense_text' => $expenseText ?: null,
                'bill_id' => $zohoResult['bill_id'] ?? ($billNumber ?: null),
                'bill_text' => $billText ?: null,
                'vendor_id' => optional($vendor)->id,
                'vendor_name' => $validated['vendor_name'] ?? optional($vendor)->contact_name,
                'bank_account_number' => $validated['bank_account_number'],
                'ifsc_code' => $validated['ifsc_code'],
                'source_bank_account' => $sourceBankAccount,
                'amount' => $validated['amount'],
                'paid_amount' => 0,
                'remarks' => $validated['remarks'] ?? null,
                'user_id' => $user->id,
            ];

            $submissionStage = 'saving the expense in ABM';
            $client = Http::withOptions(['connect_timeout' => 10])->timeout(90)->acceptJson()->asMultipart();
            $attachmentHandle = null;
            try {
                if ($attachment) {
                    $attachmentHandle = fopen($attachment->getRealPath(), 'r');
                    if ($attachmentHandle === false) { throw new \RuntimeException('Unable to read attachment.'); }
                    $client = $client->attach('attachment', $attachmentHandle, $attachment->getClientOriginalName());
                }

                $response = $client->post('https://abm.spurspaces.com/api/abm-expenses/other-expense', $apiPayload);
            } finally {
                if (is_resource($attachmentHandle)) {
                    fclose($attachmentHandle);
                }
            }

            $data = $response->json() ?: [];
            if ($response->successful() && !empty($data['success'])) {
                return redirect()->route('admin.otherExpenseList')->with('success', $data['message'] ?? 'Other expense request submitted successfully.');
            }

            $message = $data['message'] ?? null;
            if (!$message && !empty($data['errors'])) {
                $message = collect($data['errors'])->flatten()->implode(' ');
            }

            $message = $message ?: 'Unable to store the other expense in ABM.';
            if ($zohoCreated) {
                $message .= ' Zoho was already updated; check the record before submitting again.';
            }

            return redirect()->route('admin.otherExpenseList')->with('other_expense_error', true)
                ->withInput()->with('error', $message);
        } catch (\Throwable $exception) {
            $errorReference = strtoupper(substr(bin2hex(random_bytes(6)), 0, 12));
            Log::error('Other expense submission failed.', [
                'error_reference' => $errorReference,
                'stage' => $submissionStage,
                'zoho_created' => $zohoCreated,
                'user_id' => $user->id,
                'exception_class' => get_class($exception),
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            $message = $zohoCreated
                ? 'Zoho created the expense, but ABM could not save it. Check Zoho before retrying to avoid a duplicate.'
                : 'Unable to complete the expense while ' . $submissionStage . ': ' . $exception->getMessage();

            return redirect()->route('admin.otherExpenseList')->with('other_expense_error', true)->withInput()
                ->with('error', $message . ' Error reference: ' . $errorReference);
        }
    }

    public function otherExpenseList(Request $request)
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'status' => ['nullable', 'in:all,paid,unpaid,partial_paid,force_closed'],
        ]);

        $hasStatusColumn = Schema::hasColumn('other_expenses', 'status');
        $query = OtherExpense::with(['branch', 'vendor', 'creator', 'paidHistories']);

        if (!empty($validated['search'])) {
            $search = trim($validated['search']);
            $query->where(function ($query) use ($search) {
                $query->where('vendor_name', 'like', "%{$search}%")
                    ->orWhere('expense_id', 'like', "%{$search}%")
                    ->orWhere('bill_id', 'like', "%{$search}%")
                    ->orWhere('remarks', 'like', "%{$search}%")
                    ->orWhere('bank_account_number', 'like', "%{$search}%")
                    ->orWhere('ifsc_code', 'like', "%{$search}%");
            
                if (ctype_digit($search)) {
                    $query->orWhere('id', $search);
                }
            });
        }

        if (!empty($validated['date_from'])) {
            $query->whereDate('expense_date', '>=', $validated['date_from']);
        }
        if (!empty($validated['date_to'])) {
            $query->whereDate('expense_date', '<=', $validated['date_to']);
        }

        $selectedStatus = $validated['status'] ?? null;
        if ($hasStatusColumn && $selectedStatus !== 'all' && $selectedStatus !== 'force_closed') {
            $query->where(function ($query) {
                $query->whereNull('status')->orWhere('status', '!=', 'force_closed');
            });
        }

        switch ($selectedStatus) {
            case 'paid':
                $query->where('pending_amount', '<=', 0);
                break;
            case 'unpaid':
                $query->where('paid_amount', '<=', 0)->where('pending_amount', '>', 0);
                break;
            case 'partial_paid':
                $query->where('paid_amount', '>', 0)->where('pending_amount', '>', 0);
                break;
            case 'force_closed':
                $hasStatusColumn ? $query->where('status', 'force_closed') : $query->whereRaw('1 = 0');
                break;
            case 'all':
                break;
            default:
                $query->where('pending_amount', '>', 0);
                break;
        }

        $otherExpenses = $query->orderByDesc('expense_date')->orderByDesc('id')
            ->paginate(20)->withQueryString();

        $options = $this->otherExpenseOptions();
        $expenseOptionsError = $options['success'] ? null : $options['message'];
        $chartOfAccounts = $options['data']['chartOfAccounts'] ?? [];
        $vendorList = collect($options['data']['vendorList'] ?? [])->map(fn ($vendor) => (object) $vendor);
        $zohoTax = collect($options['data']['zohoTax'] ?? [])->map(fn ($tax) => (object) $tax);
        $warehouse = Warehouse::where('other_exp_active', 1)->orderBy('name')->get();
        $otherExpenseCompanyNames = collect(['Ace Tools Pvt Ltd', 'HATIMI EXIM', 'BMI EXIM']);
        $otherExpenseExportMonth = now('Asia/Kolkata')->format('Y-m');

        return view('backend.statement.otherExpenseListing', compact(
            'otherExpenses', 'hasStatusColumn', 'chartOfAccounts', 'vendorList', 'zohoTax', 'warehouse', 'expenseOptionsError',
            'otherExpenseCompanyNames', 'otherExpenseExportMonth'
        ));
    }

    public function exportOthersExpenseList(Request $request)
    {
        abort_unless($request->user(), 403);

        $data = $request->validate([
            'other_expense_company' => ['required', 'string', 'in:Ace Tools Pvt Ltd,HATIMI EXIM,BMI EXIM'],
            'other_expense_month' => ['required', 'date_format:Y-m'],
            'other_expense_ids' => ['nullable', 'array', 'max:10000'],
            'other_expense_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $companySettings = [
            'Ace Tools Pvt Ltd' => ['branch_ids' => [1, 2, 6], 'debit_account' => '235605001202'],
            'HATIMI EXIM' => ['branch_ids' => [7], 'debit_account' => '82805002818'],
            'BMI EXIM' => ['branch_ids' => [8], 'debit_account' => '82805002906'],
        ];
        $settings = $companySettings[$data['other_expense_company']];
        $month = \Carbon\Carbon::createFromFormat('!Y-m', $data['other_expense_month'], 'Asia/Kolkata');
        $nextMonth = $month->copy()->addMonth();
        $selectedIds = collect($data['other_expense_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $query = OtherExpense::query()
            ->whereIn('branch_id', $settings['branch_ids'])
            ->where('pending_amount', '<', 0)
            ->whereDate('expense_date', '>=', $month->toDateString())
            ->whereDate('expense_date', '<', $nextMonth->toDateString());

        if ($selectedIds->isNotEmpty()) {
            $query->whereIn('id', $selectedIds->all());
        }

        $otherExpenses = $query->orderBy('expense_date')->orderBy('id')->get();

        if ($otherExpenses->isEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'other_expense_month' => ['No other expenses match the selected company and month.'],
            ]);
        }

        if ($selectedIds->isNotEmpty() && $otherExpenses->count() !== $selectedIds->count()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'other_expense_ids' => ['One or more selected expenses do not match the selected company and month.'],
            ]);
        }

        $downloadedAt = now('Asia/Kolkata');
        $rows = [];
        $errors = [];
        $csvText = function ($value) {
            $value = (string) $value;
            return preg_match('/^[\s]*[=+@-]/u', $value) ? "'" . $value : $value;
        };

        foreach ($otherExpenses as $otherExpense) {
            $beneficiaryName = trim((string) $otherExpense->vendor_name);
            $beneficiaryAccount = trim((string) $otherExpense->bank_account_number);
            $ifscCode = trim((string) $otherExpense->ifsc_code);
            $pendingAmount = max(0, (float) $otherExpense->pending_amount);

            foreach ([
                'beneficiary name' => $beneficiaryName,
                'beneficiary account' => $beneficiaryAccount,
                'IFSC code' => $ifscCode,
            ] as $field => $value) {
                if ($value === '') {
                    $errors[] = 'Other expense #' . $otherExpense->id . ': missing ' . $field . '.';
                }
            }

            $rows[] = [
                'PAB_VENDOR',
                'NEFT',
                "'" . ltrim($settings['debit_account'], "'"),
                $csvText($beneficiaryName),
                "'" . ltrim($beneficiaryAccount, "'"),
                $csvText($ifscCode),
                number_format($pendingAmount, 2, '.', ''),
                $downloadedAt->format('d-m-Y'),
                'IMPREST',
            ];
        }

        if ($errors) {
            throw \Illuminate\Validation\ValidationException::withMessages(['bank_details' => $errors]);
        }

        $filename = 'Other_Expense_' . $month->format('F_Y') . '_'
            . $downloadedAt->format('H_i_s') . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $output = fopen('php://output', 'w');
            fputcsv($output, [
                'PYMT_PROD_TYPE_CODE', 'PYMT_MODE', 'DEBIT_ACC_NO', 'BNF_NAME',
                'BENE_ACC_NO', 'BENE_IFSC', 'AMOUNT', 'PYMT_DATE', 'REMARK',
            ], ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($output, $row, ',', '"', '');
            }
            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function updateOtherExpensePaidAmount(Request $request, OtherExpense $otherExpense)
    {
        $validated = $request->validate([
            'paid_amount' => ['required', 'numeric', 'gt:0'],
        ]);
        $paymentAmount = (float) $validated['paid_amount'];

        $result = DB::transaction(function () use ($otherExpense, $paymentAmount) {
            $lockedExpense = OtherExpense::query()->lockForUpdate()->findOrFail($otherExpense->id);
            $requestedAmount = (float) $lockedExpense->amount;
            $previousPaidAmount = max(0, (float) $lockedExpense->paid_amount);
            $remainingAmount = max(0, $requestedAmount - $previousPaidAmount);

            if ($paymentAmount > $remainingAmount) {
                return false;
            }

            $updatedPaidAmount = $previousPaidAmount + $paymentAmount;
            $pendingAmount = max(0, $requestedAmount - $updatedPaidAmount);
            $lockedExpense->paid_amount = $updatedPaidAmount;
            if (Schema::hasColumn('other_expenses', 'status')) {
                $lockedExpense->status = $pendingAmount <= 0 ? 'paid' : 'partial_paid';
            }
            $lockedExpense->save();

            ExpensePaidHistory::create([
                'expense_id' => $lockedExpense->id,
                'type' => 'others',
                'amount' => $paymentAmount,
            ]);
            return true;
        });

        if (!$result) {
            return back()->withErrors(['paid_amount' => 'Payment amount cannot exceed the remaining pending amount.']);
        }
        return back()->with('success', 'Other expense paid amount updated successfully.');
    }

    public function forceCloseOtherExpense(OtherExpense $otherExpense)
    {
        if (!Schema::hasColumn('other_expenses', 'status')) {
            return back()->with('error', 'The other expenses status column is missing.');
        }
        $otherExpense->status = 'force_closed';
        $otherExpense->save();
        return back()->with('success', 'Other expense force closed successfully.');
    }

    public function imprestList(Request $request)
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'status' => ['nullable', 'in:all,paid,unpaid,partial_paid,force_closed'],
        ]);

        $hasStatusColumn = Schema::hasColumn('imprest_requests', 'status');

        $query = ImprestRequest::with([
            'paidHistories',
            'bankAccount:zoho_imprest_account_id,bank_account_no,ifsc_code,source,source_account',
        ]);

        if (!empty($validated['search'])) {
            $search = trim($validated['search']);

            $query->where(function ($query) use ($search) {
                $query->where('staff_name', 'like', "%{$search}%")
                    ->orWhere('staff_zoho_imprest_id', 'like', "%{$search}%")
                    ->orWhere('id', $search);
            });
        }

        if (!empty($validated['date_from'])) {
            $query->whereDate('request_date', '>=', $validated['date_from']);
        }

        if (!empty($validated['date_to'])) {
            $query->whereDate('request_date', '<=', $validated['date_to']);
        }

        $selectedStatus = $validated['status'] ?? null;

        if ($hasStatusColumn && $selectedStatus !== 'all' && $selectedStatus !== 'force_closed') {
            $query->where(function ($query) {
                $query->whereNull('status')->orWhere('status', '!=', 'force_closed');
            });
        }

        switch ($selectedStatus) {
            case 'paid':
                $query->where('pending_amount', '<=', 0);
                break;

            case 'unpaid':
                $query->where('paid_amount', '<=', 0)
                    ->where('pending_amount', '>', 0);
                break;

            case 'partial_paid':
                $query->where('paid_amount', '>', 0)
                    ->where('pending_amount', '>', 0);
                break;

            case 'force_closed':
                $hasStatusColumn
                    ? $query->where('status', 'force_closed')
                    : $query->whereRaw('1 = 0');
                break;

            case 'all':
                break;

            default:
                $query->where('pending_amount', '>', 0);
                break;
        }

        $imprestRequests = $query
            ->orderByDesc('request_date')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $imprestSourceNames = EmployeeImprestBankAccount::query()
            ->whereNotNull('source')
            ->where('source', '<>', '')
            ->distinct()
            ->orderBy('source')
            ->pluck('source');

        $imprestExportMonth = now('Asia/Kolkata')->format('Y-m');

        return view('backend.statement.imprestListing', compact(
            'imprestRequests',
            'hasStatusColumn',
            'imprestSourceNames',
            'imprestExportMonth'
        ));
    }

    public function exportImprestRequest(Request $request)
    {
        abort_unless($request->user(), 403);

        $data = $request->validate([
            'imprest_source' => ['required', 'string', 'max:255'],
            'imprest_month' => ['required', 'date_format:Y-m'],
            'imprest_request_ids' => ['nullable', 'array', 'max:10000'],
            'imprest_request_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $sourceExists = EmployeeImprestBankAccount::query()
            ->where('source', $data['imprest_source'])
            ->exists();

        if (!$sourceExists) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'imprest_source' => ['Select a valid imprest source.'],
            ]);
        }

        $month = \Carbon\Carbon::createFromFormat(
            '!Y-m',
            $data['imprest_month'],
            'Asia/Kolkata'
        );
        
        $selectedIds = collect($data['imprest_request_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $nextMonth = $month->copy()->addMonth();
        $query = ImprestRequest::query()
            ->with('bankAccount')
            ->where('pending_amount', '>', 0)
            ->whereDate('request_date', '>=', $month->toDateString())
            ->whereDate('request_date', '<', $nextMonth->toDateString())
            ->whereHas('bankAccount', function ($query) use ($data) {
                $query->where('source', $data['imprest_source']);
            });

        if ($selectedIds->isNotEmpty()) {
            $query->whereIn('id', $selectedIds->all());
        }

        $imprestRequests = $query
            ->orderBy('request_date')
            ->orderBy('id')
            ->get();

        if ($imprestRequests->isEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'imprest_month' => ['No imprest requests match the selected source and month.'],
            ]);
        }

        if ($selectedIds->isNotEmpty() && $imprestRequests->count() !== $selectedIds->count()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'imprest_request_ids' => [
                    'One or more selected requests do not match the selected source and month.',
                ],
            ]);
        }

        $downloadedAt = now('Asia/Kolkata');
        $rows = [];
        $errors = [];

        $csvText = function ($value) {
            $value = (string) $value;
            return preg_match('/^[\s]*[=+@-]/u', $value) ? "'" . $value : $value;
        };

        foreach ($imprestRequests as $imprestRequest) {
            $bankAccount = $imprestRequest->bankAccount;
            $staffName = trim((string) $imprestRequest->staff_name);
            $sourceAccount = trim((string) optional($bankAccount)->source_account);
            $beneficiaryAccount = trim((string) optional($bankAccount)->bank_account_no);
            $ifscCode = trim((string) optional($bankAccount)->ifsc_code);
            $pendingAmount = max(0, (float) $imprestRequest->pending_amount);

            $required = [
                'staff name' => $staffName,
                'source account' => $sourceAccount,
                'beneficiary account' => $beneficiaryAccount,
                'IFSC code' => $ifscCode,
            ];

            foreach ($required as $field => $value) {
                if ($value === '') {
                    $errors[] = 'Imprest request #' . $imprestRequest->id . ': missing ' . $field . '.';
                }
            }

            $rows[] = [
                'PAB_VENDOR',
                'NEFT',
                "'" . ltrim($sourceAccount, "'"),
                $csvText($staffName),
                "'" . ltrim($beneficiaryAccount, "'"),
                $csvText($ifscCode),
                number_format($pendingAmount, 2, '.', ''),
                $downloadedAt->format('d-m-Y'),
                'IMPREST',
            ];
        }

        if ($errors) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'bank_details' => $errors,
            ]);
        }

        $filename = 'Imprest_Request_'
            . $month->format('F_Y')
            . '_'
            . $downloadedAt->format('H_i_s')
            . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $output = fopen('php://output', 'w');
            fputcsv($output, [
                'PYMT_PROD_TYPE_CODE',
                'PYMT_MODE',
                'DEBIT_ACC_NO',
                'BNF_NAME',
                'BENE_ACC_NO',
                'BENE_IFSC',
                'AMOUNT',
                'PYMT_DATE',
                'REMARK',
            ], ',', '"', '');

            foreach ($rows as $row) {
                fputcsv($output, $row, ',', '"', '');
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function expensesList(Request $request)
    {
        $accountId = trim((string) $request->query('staff_zoho_imprest_id'));

        if ($accountId === '') {
            return back()->with('error', 'The staff imprest account is missing.');
        }

        $allTransactions = [];
        $page = 1;
        $perPage = 200;
        $maxLoop = 100; // safety
        $loopCount = 0;
        $url = 'https://mazingbusiness.com/mazing_laravel/zoho/get_manager_imprest_account_transation';
    
        do {
            try {
                $response = Http::timeout(60)->acceptJson()->get($url, [
                    'account_id' => $accountId,
                    'page'       => $page,
                    'per_page'   => $perPage,
                ]);
                $data = $response->json() ?: [];
            } catch (\Throwable $exception) {
                Log::error('Unable to retrieve staff imprest statement.', [
                    'account_id' => $accountId,
                    'exception' => $exception->getMessage(),
                ]);

                return back()->with('error', 'Unable to retrieve the staff expense statement. Please try again.');
            }

            if (!$response->successful() || empty($data['status'])) {
                Log::warning('Zoho staff imprest statement request failed.', [
                    'account_id' => $accountId,
                    'http_status' => $response->status(),
                    'response' => $data,
                ]);

                return back()->with('error', $data['message'] ?? 'Unable to retrieve the staff expense statement (HTTP ' . $response->status() . ').');
            }
    
            $transactions = $data['transactions'] ?? [];
            // echo "<pre>"; print_r($transactions ); die;
            $count = count($transactions);
    
            if ($count > 0) {
                $allTransactions = array_merge($allTransactions, $transactions);
            }
    
            $page++;
            $loopCount++;
    
            // continue only when page looks full
            $hasMore = ($count === $perPage);
    
        } while ($hasMore && $loopCount < $maxLoop);

        $closingBalance = collect($allTransactions)->sum(function ($transaction) {
            return (float) ($transaction['debit_amount'] ?? 0)
                - (float) ($transaction['credit_amount'] ?? 0);
        });
        // echo "<pre>"; print_r($allTransactions); die;
        return view('backend.staff.expensesList', [
            'transactions'    => $allTransactions,
            'closingBalance'  => $closingBalance,
            'staffImprestAccountId' => $accountId,
        ]);
    }

    public function updatePaidAmount(Request $request, ImprestRequest $imprestRequest)
    {
        $validated = $request->validate([
            'paid_amount' => ['required', 'numeric', 'gt:0'],
        ]);

        $paymentAmount = (float) $validated['paid_amount'];

        $result = DB::transaction(function () use ($imprestRequest, $paymentAmount) {
            $lockedRequest = ImprestRequest::query()
                ->lockForUpdate()
                ->findOrFail($imprestRequest->id);

            $requestedAmount = (float) $lockedRequest->requested_amount;
            $previousPaidAmount = max(0, (float) $lockedRequest->paid_amount);
            $remainingAmount = max(0, $requestedAmount - $previousPaidAmount);

            if ($paymentAmount > $remainingAmount) {
                return false;
            }

            $updatedPaidAmount = $previousPaidAmount + $paymentAmount;
            $pendingAmount = max(0, $requestedAmount - $updatedPaidAmount);
            $lockedRequest->paid_amount = $updatedPaidAmount;

            if (Schema::hasColumn('imprest_requests', 'status')) {
                if ($pendingAmount <= 0) {
                    $lockedRequest->status = 'paid';
                } elseif ($updatedPaidAmount > 0) {
                    $lockedRequest->status = 'partial_paid';
                } else {
                    $lockedRequest->status = 'unpaid';
                }
            }

            $lockedRequest->save();

            ExpensePaidHistory::create([
                'expense_id' => $lockedRequest->id,
                'type' => 'imprest',
                'amount' => $paymentAmount,
            ]);

            return true;
        });

        if (!$result) {
            return back()->withErrors([
                'paid_amount' => 'Payment amount cannot exceed the remaining pending amount.',
            ]);
        }

        return back()->with('success', 'Paid amount updated successfully.');
    }

    public function forceClose(ImprestRequest $imprestRequest)
    {
        if (!Schema::hasColumn('imprest_requests', 'status')) {
            return back()->with('error', 'The imprest request status column is missing.');
        }

        $imprestRequest->status = 'force_closed';
        $imprestRequest->save();

        return back()->with('success', 'Imprest request force closed successfully.');
    }

    public function addNewVendor(Request $request)
    {
        if (!$request->user()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        foreach (['gst_no', 'bank_account_number', 'bank_name', 'bank_ifsc_code'] as $field) {
            $value = $request->input($field);
            if (is_string($value)) {
                $value = trim($value);
                $request->merge([
                    $field => in_array($field, ['gst_no', 'bank_ifsc_code'], true)
                        ? strtoupper($value)
                        : $value,
                ]);
            }
        }

        $validator = Validator::make($request->all(), [
            'gst_no' => ['required', 'string', 'max:50'],
            'bank_account_number' => ['required', 'string', 'max:50'],
            'bank_name' => ['required', 'string', 'max:150'],
            'bank_ifsc_code' => ['required', 'string', 'max:20'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        return $this->mazingLogisticsApi('POST', '/api/add-new-vendor', $validator->validated());
    }

    /**
     * Keep Mazing credentials server-side; browser requests use ABM's session/CSRF.
     */
    private function mazingLogisticsApi(string $method, string $path, array $data = []): JsonResponse
    {
        try {
            $client = Http::withOptions(['connect_timeout' => 10, 'allow_redirects' => false])
                ->acceptJson()->timeout($method === 'POST' ? 180 : 60);
            $token = trim((string) (config('services.mazing.token') ?: env('MAZING_API_TOKEN') ?: env('REMOTE_ABM_TOKEN_TWO', '')));
            if ($path === '/api/logistics-vendor-bills' && $token === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Mazing bill API access is not configured. Set MAZING_API_TOKEN on ABM to match REMOTE_ABM_TOKEN_TWO on Mazing.',
                ], 503);
            }
            if ($token !== '') {
                $client = $client->withToken($token);
            }

            $url = 'https://mazingbusiness.com/mazing_laravel' . $path;
            $upstream = $method === 'POST'
                ? $client->asJson()->post($url, $data)
                : $client->get($url, $data);
            $body = $upstream->json();

            if (!is_array($body)) {
                $authenticationFailure = in_array($upstream->status(), [301, 302, 303, 307, 308, 401, 403, 419], true);
                return response()->json([
                    'success' => false,
                    'message' => $authenticationFailure
                        ? 'Mazing API authentication failed. Configure server-to-server access on Mazing.'
                        : 'Mazing returned an invalid API response. Please try again.',
                ], 502);
            }

            if ($upstream->successful() && (!array_key_exists('success', $body)
                || ($path === '/api/transport-carriers' && !is_array($body['data'] ?? null)))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Mazing returned an invalid logistics response.',
                ], 502);
            }

            return response()->json($body, $upstream->status());
        } catch (\Throwable $exception) {
            Log::error('Mazing logistics API request failed.', [
                'path' => $path,
                'exception_class' => get_class($exception),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Unable to connect to Mazing. Please try again.',
            ], 502);
        }
    }

    public function getTransportCarriers(): JsonResponse
    {
        return $this->mazingLogisticsApi('GET', '/api/transport-carriers');
    }

    public function getLogisticsVendorBills(Request $request)
    {
        $validated = $request->validate(['vendor_id' => ['required', 'string', 'max:100']]);
        return $this->mazingLogisticsApi('GET', '/api/logistics-vendor-bills', $validated);
    }

    public function createLogisticsVendorBill(Request $request)
    {
        $validated = $request->validate([
            'bill_number' => ['required', 'string', 'max:100'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'hsncode' => ['required', 'string', 'max:20'],
            'carrier_id' => ['required', 'integer'],
            'gst_no' => ['required', 'string', 'max:50'],
            'zoho_gst_tax_id' => ['required', 'string', 'max:100'],
            'product_type' => ['required', 'in:service'],
        ]);
        return $this->mazingLogisticsApi('POST', '/api/logistics-vendor-bills', $validated);
    }

    public function submitLogisticsExpenseRequest(Request $request)
    {
        $validated = $request->validate([
            'carrier_id' => ['required', 'integer'],
            'company' => ['required', 'string', 'in:Ace Tools Pvt Ltd,BMI Exim,Hatimi Exim',],
            'type' => ['required', 'integer', 'in:1,2'],
            'against_bill_no' => ['nullable', 'required_if:type,1', 'string', 'max:100', 'not_in:__new_bill__'],
            'requested_amount' => ['required', 'numeric', 'gt:0'],
    
            // Bank details are displayed/submitted by Blade.
            // The final payload uses the authoritative Mazing carrier values.
            'bank_account_number' => ['required', 'string', 'max:50'],
            'bank_name' => ['required', 'string', 'max:150'],
            'bank_ifsc_code' => ['required', 'string', 'max:20'],
    
            'media' => [
                'nullable',
                'required_if:type,2',
                'file',
                'mimes:jpg,jpeg,png,pdf',
                'max:10240'
            ],
        ]);
    
        $authUser = auth()->user();
    
        $warehouse = $authUser ? Warehouse::whereKey($authUser->warehouse_id)
                ->where('active', 1)
                ->first()
            : null;
    
        if (!$authUser || !$warehouse) {
            return redirect()->route('admin.logisticExpenseList')->with('logistics_expense_error', true)
                ->withInput()
                ->with('error', 'Your active warehouse information is missing.'
                );
        }
    
        // Carrier IDs and bank details belong to Mazing, not ABM's carriers table.
        // Re-fetch the authoritative record instead of trusting submitted bank fields.
        $carrierResponse = $this->getTransportCarriers();
        $carrierData = $carrierResponse->getData(true);
        if ($carrierResponse->getStatusCode() >= 400 || empty($carrierData['success'])) {
            return redirect()->route('admin.logisticExpenseList')->with('logistics_expense_error', true)
                ->withInput()
                ->with('error', $carrierData['message'] ?? 'Unable to verify the selected Mazing party.');
        }

        $carrier = null;
        foreach ($carrierData['data'] ?? [] as $remoteCarrier) {
            if (is_array($remoteCarrier)
                && (string) ($remoteCarrier['id'] ?? '') === (string) $validated['carrier_id']
                && !empty($remoteCarrier['zoho_transport_vendor_id'])) {
                $carrier = (object) $remoteCarrier;
                break;
            }
        }
    
        if (!$carrier) {
            return redirect()->route('admin.logisticExpenseList')->with('logistics_expense_error', true)
                ->withInput()
                ->with('error', 'The selected logistics party is invalid.');
        }
    
        /*Check Bank Details
        | Bank details must already exist against the selected carrier.
        */
        if (
            empty($carrier->bank_account_number) ||
            empty($carrier->bank_name) ||
            empty($carrier->bank_ifsc_code)
        ) {
            return redirect()->route('admin.logisticExpenseList')->with('logistics_expense_error', true)
                ->withInput()
                ->with('error','Bank details are missing for the selected logistics party.');
        }
    
        /*Prepare ABM Payload*/
        $payload = [
            'type' => $validated['type'],
            'warehouse_id' => $warehouse->id,
            'party' => $carrier->name,
            'company' => $validated['company'],
            'zoho_vendor_id' =>$carrier->zoho_transport_vendor_id,
            'zoho_transporter_id' => $carrier->zoho_transporter_id ?? '',
            'gstin' => $carrier->gstin,
            'address' =>$carrier->address ?? '',
            'bank_account_number' =>$carrier->bank_account_number,
            'bank_name' =>$carrier->bank_name,
            'bank_ifsc_code' =>strtoupper($carrier->bank_ifsc_code),
    
            /*Expense Details*/
            'against_bill_no' => (int) $validated['type'] === 1 ? $validated['against_bill_no'] : '',
            'requested_amount' =>$validated['requested_amount'],
            'user_id' =>$authUser->id,
        ];
        
        $mediaHandle = null;
        try {
            $client = Http::withOptions(['connect_timeout' => 10])->timeout(90)->acceptJson()->asMultipart();
    
            /*Attach Media*/
            if ($request->hasFile('media')) {
                $media = $request->file('media');
                $mediaHandle = fopen($media->getRealPath(), 'r');
                if ($mediaHandle === false) {
                    throw new \RuntimeException('Unable to read the uploaded media.');
                }
    
                $client = $client->attach('media', $mediaHandle,
                    $media->getClientOriginalName());
            }
    
            /*Send Request To ABM*/
            $response = $client->post(
                'https://abm.spurspaces.com/api/abm-expenses/logistics-expense',
                $payload
            );
    
            $data = $response->json() ?: [];
    
            /*Success*/
            if (
                $response->successful() &&
                !empty($data['success'])
            ) {
                return redirect()->route('admin.logisticExpenseList')->with('success', $data['message'] ?? 'Logistics expense request submitted successfully.');
            }
    
            /*API Validation/Error Message*/
            $message = $data['message'] ?? null;
    
            if (!$message && !empty($data['errors'])) {
                $message = collect($data['errors'])
                    ->flatten()
                    ->implode(' ');
            }
    
            Log::warning(
                'Logistics expense request rejected by ABM.',
                [
                    'user_id' => $authUser->id,
                    'carrier_id' => $carrier->id,
                    'warehouse_id' => $warehouse->id,
                    'http_status' => $response->status(),
                    'response' => $data ?: $response->body(),
                ]
            );
    
            return redirect()->route('admin.logisticExpenseList')->with('logistics_expense_error', true)
                ->withInput()
                ->with('error', $message ?: 'Unable to submit the logistics expense request.');
    
        } catch (\Throwable $exception) {
            Log::error(
                'Logistics expense request API failed.',
                [
                    'user_id' => $authUser->id,
                    'carrier_id' => $carrier->id,
                    'message' => $exception->getMessage(),
                ]
            );
    
            return redirect()->route('admin.logisticExpenseList')->with('logistics_expense_error', true)
                ->withInput()
                ->with('error', 'Unable to connect to the logistics expense service. Please try again.');
        } finally {
            if (is_resource($mediaHandle)) {
                fclose($mediaHandle);
            }
        }
    }

    public function logisticExpenseList(Request $request)
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'status' => ['nullable', 'in:all,paid,unpaid,partial_paid,force_closed'],
        ]);

        $hasStatusColumn = Schema::hasColumn('logistics_expenses', 'status');
        $query = LogisticsExpense::with(['warehouse', 'paidHistories']);

        if (!empty($validated['search'])) {
            $search = trim($validated['search']);

            $query->where(function ($query) use ($search) {
                $query->where('party', 'like', "%{$search}%")
                    ->orWhere('gstin', 'like', "%{$search}%")
                    ->orWhere('zoho_vendor_id', 'like', "%{$search}%")
                    ->orWhere('against_bill_no', 'like', "%{$search}%")
                    ->orWhere('id', $search);
            });
        }

        if (!empty($validated['date_from'])) {
            $query->whereDate('request_date', '>=', $validated['date_from']);
        }

        if (!empty($validated['date_to'])) {
            $query->whereDate('request_date', '<=', $validated['date_to']);
        }

        $selectedStatus = $validated['status'] ?? null;

        if ($hasStatusColumn && $selectedStatus !== 'all' && $selectedStatus !== 'force_closed') {
            $query->where(function ($query) {
                $query->whereNull('status')->orWhere('status', '!=', 'force_closed');
            });
        }

        switch ($selectedStatus) {
            case 'paid':
                $query->where('pending_amount', '<=', 0);
                break;
            case 'unpaid':
                $query->where('paid_amount', '<=', 0)->where('pending_amount', '>', 0);
                break;
            case 'partial_paid':
                $query->where('paid_amount', '>', 0)->where('pending_amount', '>', 0);
                break;
            case 'force_closed':
                $hasStatusColumn
                    ? $query->where('status', 'force_closed')
                    : $query->whereRaw('1 = 0');
                break;
            case 'all':
                break;
            default:
                $query->where('pending_amount', '>', 0);
                break;
        }

        $logisticsExpenses = $query
            ->orderByDesc('request_date')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $authUser = $request->user();
        $warehouse = $authUser ? Warehouse::whereKey($authUser->warehouse_id)->where('active', 1)->first() : null;
        $warehouses = Warehouse::where('active', 1)->orderBy('name')->get();
        $zohoTaxes = \App\Models\ZohoTax::where('status', 'Active')
            ->whereNotNull('tax_id')->orderBy('tax_name')->get();

        $logisticsCompanyNames = LogisticsExpense::query()
            ->whereNotNull('company')
            ->where('company', '<>', '')
            ->distinct()
            ->orderBy('company')
            ->pluck('company');

        $logisticsExportMonth = now('Asia/Kolkata')->format('Y-m');

        return view('backend.statement.logisticExpenseListing', compact(
            'authUser', 'warehouse', 'warehouses', 'zohoTaxes',

            'logisticsExpenses',
            'hasStatusColumn',
            'logisticsCompanyNames',
            'logisticsExportMonth'
        ));
    }

    public function exportLogisticExpenseList(Request $request)
    {
        abort_unless($request->user(), 403);

        $data = $request->validate([
            'logistics_company' => ['required', 'string', 'max:255'],
            'logistics_month' => ['required', 'date_format:Y-m'],
            'logistics_expense_ids' => ['nullable', 'array', 'max:10000'],
            'logistics_expense_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $debitAccounts = [
            'ACE TOOLS PVT LTD' => '235605001202',
            'HATIMI EXIM' => '82805002818',
            'BMI EXIM' => '82805002906',
        ];
        $normalizedCompany = strtoupper(trim($data['logistics_company']));

        if (!isset($debitAccounts[$normalizedCompany])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'logistics_company' => ['No debit account is configured for the selected company.'],
            ]);
        }

        $companyExists = LogisticsExpense::query()
            ->where('company', $data['logistics_company'])
            ->exists();

        if (!$companyExists) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'logistics_company' => ['Select a valid logistics company.'],
            ]);
        }

        $month = \Carbon\Carbon::createFromFormat(
            '!Y-m',
            $data['logistics_month'],
            'Asia/Kolkata'
        );
        $nextMonth = $month->copy()->addMonth();
        $selectedIds = collect($data['logistics_expense_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $query = LogisticsExpense::query()
            ->where('company', $data['logistics_company'])
            ->where('pending_amount', '>', 0)
            ->whereDate('request_date', '>=', $month->toDateString())
            ->whereDate('request_date', '<', $nextMonth->toDateString());

        if ($selectedIds->isNotEmpty()) {
            $query->whereIn('id', $selectedIds->all());
        }

        $logisticsExpenses = $query
            ->orderBy('request_date')
            ->orderBy('id')
            ->get();

        if ($logisticsExpenses->isEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'logistics_month' => ['No logistics expenses match the selected company and month.'],
            ]);
        }

        if ($selectedIds->isNotEmpty() && $logisticsExpenses->count() !== $selectedIds->count()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'logistics_expense_ids' => [
                    'One or more selected expenses do not match the selected company and month.',
                ],
            ]);
        }

        $downloadedAt = now('Asia/Kolkata');
        $debitAccount = $debitAccounts[$normalizedCompany];
        $rows = [];
        $errors = [];

        $csvText = function ($value) {
            $value = (string) $value;
            return preg_match('/^[\s]*[=+@-]/u', $value) ? "'" . $value : $value;
        };

        foreach ($logisticsExpenses as $logisticsExpense) {
            $party = trim((string) $logisticsExpense->party);
            $beneficiaryAccount = trim((string) $logisticsExpense->bank_account_number);
            $ifscCode = trim((string) $logisticsExpense->bank_ifsc_code);
            $pendingAmount = max(0, (float) $logisticsExpense->pending_amount);

            foreach ([
                'party' => $party,
                'beneficiary account' => $beneficiaryAccount,
                'IFSC code' => $ifscCode,
            ] as $field => $value) {
                if ($value === '') {
                    $errors[] = 'Logistics expense #' . $logisticsExpense->id . ': missing ' . $field . '.';
                }
            }

            $rows[] = [
                'PAB_VENDOR',
                'NEFT',
                "'" . ltrim($debitAccount, "'"),
                $csvText($party),
                "'" . ltrim($beneficiaryAccount, "'"),
                $csvText($ifscCode),
                number_format($pendingAmount, 2, '.', ''),
                $downloadedAt->format('d-m-Y'),
                'IMPREST',
            ];
        }

        if ($errors) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'bank_details' => $errors,
            ]);
        }

        $filename = 'Logistics_Expense_'
            . $month->format('F_Y')
            . '_'
            . $downloadedAt->format('H_i_s')
            . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $output = fopen('php://output', 'w');
            fputcsv($output, [
                'PYMT_PROD_TYPE_CODE',
                'PYMT_MODE',
                'DEBIT_ACC_NO',
                'BNF_NAME',
                'BENE_ACC_NO',
                'BENE_IFSC',
                'AMOUNT',
                'PYMT_DATE',
                'REMARK',
            ], ',', '"', '');

            foreach ($rows as $row) {
                fputcsv($output, $row, ',', '"', '');
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function updateLogisticPaidAmount(Request $request, LogisticsExpense $logisticsExpense)
    {
        $validated = $request->validate([
            'paid_amount' => ['required', 'numeric', 'gt:0'],
        ]);

        $paymentAmount = (float) $validated['paid_amount'];

        $result = DB::transaction(function () use ($logisticsExpense, $paymentAmount) {
            $lockedExpense = LogisticsExpense::query()
                ->lockForUpdate()
                ->findOrFail($logisticsExpense->id);
            $requestedAmount = (float) $lockedExpense->requested_amount;
            $previousPaidAmount = max(0, (float) $lockedExpense->paid_amount);
            $remainingAmount = max(0, $requestedAmount - $previousPaidAmount);

            if ($paymentAmount > $remainingAmount) {
                return false;
            }

            $updatedPaidAmount = $previousPaidAmount + $paymentAmount;
            $pendingAmount = max(0, $requestedAmount - $updatedPaidAmount);
            $lockedExpense->paid_amount = $updatedPaidAmount;

            if (Schema::hasColumn('logistics_expenses', 'status')) {
                $lockedExpense->status = $pendingAmount <= 0
                    ? 'paid'
                    : ($updatedPaidAmount > 0 ? 'partial_paid' : 'unpaid');
            }

            $lockedExpense->save();

            ExpensePaidHistory::create([
                'expense_id' => $lockedExpense->id,
                'type' => 'logistics',
                'amount' => $paymentAmount,
            ]);

            return true;
        });

        if (!$result) {
            return back()->withErrors([
                'paid_amount' => 'Payment amount cannot exceed the remaining pending amount.',
            ]);
        }

        return back()->with('success', 'Logistics paid amount updated successfully.');
    }

    public function forceCloseLogisticExpense(LogisticsExpense $logisticsExpense)
    {
        if (!Schema::hasColumn('logistics_expenses', 'status')) {
            return back()->with('error', 'The logistics expense status column is missing.');
        }

        $logisticsExpense->status = 'force_closed';
        $logisticsExpense->save();

        return back()->with('success', 'Logistics expense force closed successfully.');
    }

    public function requestImprestAmount(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'staff_id' => ['required', 'integer'],
            'staff_name' => ['nullable', 'string', 'max:255'],
            'staff_zoho_imprest_id' => ['nullable', 'string', 'max:255'],
            'expense_type' => ['nullable', 'string', 'max:100'],
            'request_date' => ['required', 'date'],
            'balance' => ['required', 'numeric'],
            'requested_amount' => ['required', 'numeric', 'gt:0'],
        ]);

        $imprestRequest = ImprestRequest::create([
            'staff_id' => $validated['staff_id'],
            'staff_name' => $validated['staff_name'] ?? null,
            'staff_zoho_imprest_id' => $validated['staff_zoho_imprest_id'] ?? null,
            'expense_type' => $validated['expense_type'] ?? 'Imprest',
            'request_date' => $validated['request_date'],
            'balance' => $validated['balance'],
            'requested_amount' => $validated['requested_amount'],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Imprest amount request created successfully.',
            'data' => $imprestRequest->fresh(),
        ], 201);
    }

    
    public function attendanceNotification(Request $request): JsonResponse
    {
        $today = now('Asia/Kolkata')->toDateString();
    
        // $today = '2026-09-14';
    
        $templateName = 'attendance_notification';
    
        // Additional fixed WhatsApp recipient
        $additionalPhone = '9894753728';
    
        try {
    
            $managers = User::with('warehouse')
                ->where('user_title', 'head_manager')
                ->select('id', 'name', 'phone', 'warehouse_id')
                ->orderBy('id')
                ->get();
    
            foreach ($managers as $manager) {
                $manager->setAttribute(
                    'warehouse_name',
                    optional($manager->warehouse)->name
                );
            }
    
            $warehouseIds = $managers
                ->pluck('warehouse_id')
                ->filter()
                ->unique()
                ->values()
                ->all();
    
            $staffByWarehouse = collect();
    
            if ($warehouseIds) {
    
                $staffByWarehouse = Employee::with([
                    'attendances' => function ($query) use ($today) {
                        $query->where('attendance_date', $today)
                            ->select(
                                'id',
                                'emp_id',
                                'user_id',
                                'status',
                                'attendance_date',
                                'punch_time',
                                'punch_source',
                                'address',
                                'punch_location',
                                'payment_target'
                            )
                            ->orderByDesc('id');
                    },
                ])
                    ->whereIn('warehouse', $warehouseIds)
                    ->select(
                        'id',
                        'user_id',
                        'name',
                        'warehouse'
                    )
                    ->orderBy('name')
                    ->orderBy('id')
                    ->get()
                    ->map(function ($employee) {
    
                        $attendance = $employee->attendances->first();
    
                        return (object) [
                            'emp_id' => $employee->id,
                            'user_id' => $employee->user_id,
                            'staff_name' => $employee->name,
                            'warehouse_id' => $employee->warehouse,
    
                            'status' => $attendance
                                ? $attendance->status
                                : null,
    
                            'attendance_date' => $attendance
                                ? $attendance->getRawOriginal('attendance_date')
                                : null,
    
                            'punch_time' => $attendance
                                ? $attendance->getRawOriginal('punch_time')
                                : null,
    
                            'punch_source' => $attendance
                                ? $attendance->punch_source
                                : null,

                            'punch_location' => $attendance
                                ? $attendance->punch_location
                                : null,

                            'payment_target' => $attendance
                                ? $attendance->payment_target
                                : null,
    
                            'address' => $attendance
                                ? $attendance->address
                                : null,
                        ];
    
                    })
                    ->groupBy('warehouse_id');
            }
    
            $results = [];
    
            foreach ($managers as $manager) {
    
                $pdfPath = null;
    
                $result = [
                    'head_manager_id' => $manager->id,
                    'head_manager_name' => $manager->name,
                    'warehouse_id' => $manager->warehouse_id,
    
                    'sent' => false,
                    'additional_number_sent' => false,
    
                    'whatsapp_results' => [],
                ];
    
                try {
    
                    if (
                        !$manager->warehouse_id ||
                        !$manager->warehouse_name
                    ) {
                        throw new \RuntimeException(
                            'Head manager has no valid warehouse.'
                        );
                    }
    
                    /*
                    |--------------------------------------------------------------------------
                    | Validate Head Manager WhatsApp Number
                    |--------------------------------------------------------------------------
                    */
    
                    $digits = preg_replace(
                        '/\D/',
                        '',
                        (string) $manager->phone
                    );
    
                    if (strlen($digits) === 10) {
                        $digits = '91' . $digits;
                    }
    
                    if (
                        strlen($digits) !== 12 ||
                        substr($digits, 0, 2) !== '91'
                    ) {
                        throw new \RuntimeException(
                            'Head manager has no valid Indian WhatsApp phone number.'
                        );
                    }
    
                    $managerPhone = '+' . $digits;
    
                    /*
                    |--------------------------------------------------------------------------
                    | Fetch Warehouse Staff
                    |--------------------------------------------------------------------------
                    */
    
                    $staff = $staffByWarehouse
                        ->get($manager->warehouse_id, collect())
                        ->values();
    
                    /*
                    |--------------------------------------------------------------------------
                    | Attendance Summary
                    |--------------------------------------------------------------------------
                    */
    
                    $summary = [
                        'total_staff' => $staff->count(),
    
                        'present' => $staff
                            ->where('status', 'present')
                            ->count(),
    
                        'absent' => $staff
                            ->where('status', 'absent')
                            ->count(),
    
                        'holiday' => $staff
                            ->where('status', 'holiday')
                            ->count(),
    
                        'weekly_off' => $staff
                            ->where('status', 'weekly_off')
                            ->count(),
    
                        'not_recorded' => $staff
                            ->filter(function ($row) {
                                return $row->status === null;
                            })
                            ->count(),
                    ];
    
                    $result['summary'] = $summary;
    
                    /*
                    |--------------------------------------------------------------------------
                    | Create PDF Directory
                    |--------------------------------------------------------------------------
                    */
    
                    $directory = public_path('attendance');
    
                    if (
                        !is_dir($directory) &&
                        !mkdir($directory, 0755, true) &&
                        !is_dir($directory)
                    ) {
                        throw new \RuntimeException(
                            'Unable to create attendance PDF directory.'
                        );
                    }
    
                    /*
                    |--------------------------------------------------------------------------
                    | Generate Attendance PDF
                    |--------------------------------------------------------------------------
                    */
    
                    $filename = 'Attendance-'
                        . $manager->warehouse_name
                        . '-'
                        . $today
                        . '.pdf';
    
                    $pdfPath = $directory
                        . DIRECTORY_SEPARATOR
                        . $filename;
    
                    \PDF::loadView(
                        'backend.staff.attendanceSheet',
                        [
                            'manager' => $manager,
                            'staff' => $staff,
                            'summary' => $summary,
                            'attendanceDate' => $today,
                        ],
                        [],
                        [
                            'format' => 'A4-L',
                            'orientation' => 'L',
    
                            'margin_left' => 10,
                            'margin_right' => 10,
                            'margin_top' => 10,
                            'margin_bottom' => 10,
    
                            'margin_header' => 0,
                            'margin_footer' => 0,
    
                            'default_font' => 'dejavusans',
                            'default_font_size' => 9,
                        ]
                    )->save($pdfPath);
    
                    /*
                    |--------------------------------------------------------------------------
                    | Upload PDF to WhatsApp Once
                    |--------------------------------------------------------------------------
                    */
    
                    $service = new \App\Services\WhatsAppWebService();
    
                    $media = $service->uploadMedia(
                        url('public/attendance/' . $filename)
                    );
    
                    $mediaId = is_array($media)
                        ? (
                            $media['media_id']
                            ?? $media['id']
                            ?? null
                        )
                        : null;
    
                    if (!$mediaId) {
                        throw new \RuntimeException(
                            'WhatsApp attendance PDF upload failed.'
                        );
                    }
    
                    /*
                    |--------------------------------------------------------------------------
                    | Prepare WhatsApp Template
                    |--------------------------------------------------------------------------
                    */
    
                    $bodyValues = [
                        $manager->name,
                        $manager->warehouse_name,
    
                        \Carbon\Carbon::parse(
                            $today,
                            'Asia/Kolkata'
                        )->format('d-m-Y'),
                    ];
    
                    $payload = [
                        'name' => $templateName,
                        'language' => 'en_US',
    
                        'components' => [
                            [
                                'type' => 'header',
    
                                'parameters' => [
                                    [
                                        'type' => 'document',
    
                                        'document' => [
                                            'filename' => $filename,
                                            'id' => $mediaId,
                                        ],
                                    ],
                                ],
                            ],
    
                            [
                                'type' => 'body',
    
                                'parameters' => array_map(
                                    function ($value) {
                                        return [
                                            'type' => 'text',
                                            'text' => (string) $value,
                                        ];
                                    },
                                    $bodyValues
                                ),
                            ],
                        ],
                    ];
    
                    /*
                    |--------------------------------------------------------------------------
                    | WhatsApp Recipients
                    |--------------------------------------------------------------------------
                    |
                    | 1. Respective Head Manager
                    | 2. Additional Fixed Number
                    |
                    | array_unique prevents duplicate sending.
                    |--------------------------------------------------------------------------
                    */
    
                    $recipients = array_values(array_unique([
                        $managerPhone,
                        $additionalPhone,
                    ]));
    
                    /*
                    |--------------------------------------------------------------------------
                    | Send WhatsApp to Both Recipients
                    |--------------------------------------------------------------------------
                    */
    
                    foreach ($recipients as $recipient) {
    
                        $recipientResult = [
                            'phone' => $recipient,
                            'sent' => false,
                            'message_id' => null,
                        ];
    
                        try {
    
                            $response = $service->sendTemplateMessage(
                                $recipient,
                                $payload
                            );
    
                            if (
                                $response instanceof
                                \Illuminate\Http\Client\Response
                            ) {
                                $response = $response->json();
                            }
    
                            $messageId = is_array($response)
                                ? (
                                    $response['messages'][0]['id']
                                    ?? $response['message_id']
                                    ?? $response['data']['messages'][0]['id']
                                    ?? null
                                )
                                : null;
    
                            if (
                                !$messageId ||
                                (
                                    is_array($response) &&
                                    !empty($response['error'])
                                )
                            ) {
    
                                \Log::error(
                                    'WhatsApp attendance send was not confirmed.',
                                    [
                                        'manager_id' => $manager->id,
                                        'phone' => $recipient,
                                        'response' => $response,
                                    ]
                                );
    
                                throw new \RuntimeException(
                                    'WhatsApp did not confirm message acceptance.'
                                );
                            }
    
                            $recipientResult['sent'] = true;
                            $recipientResult['message_id'] = $messageId;
    
                        } catch (\Throwable $sendException) {
    
                            $reference = (string)
                                \Illuminate\Support\Str::uuid();
    
                            \Log::error(
                                'WhatsApp attendance notification failed.',
                                [
                                    'manager_id' => $manager->id,
                                    'phone' => $recipient,
                                    'reference' => $reference,
                                    'exception' => $sendException,
                                ]
                            );
    
                            $recipientResult['error_reference'] = $reference;
                            $recipientResult['message'] =
                                'Unable to send WhatsApp notification. Check server log.';
                        }
    
                        $result['whatsapp_results'][] = $recipientResult;
                    }
    
                    /*
                    |--------------------------------------------------------------------------
                    | Head Manager Notification Status
                    |--------------------------------------------------------------------------
                    */
    
                    $managerWhatsApp = collect(
                        $result['whatsapp_results']
                    )->firstWhere('phone', $managerPhone);
    
                    $result['sent'] = $managerWhatsApp['sent'] ?? false;
    
                    $result['message_id'] =
                        $managerWhatsApp['message_id'] ?? null;
    
                    /*
                    |--------------------------------------------------------------------------
                    | Additional Number Notification Status
                    |--------------------------------------------------------------------------
                    */
    
                    $additionalWhatsApp = collect(
                        $result['whatsapp_results']
                    )->firstWhere('phone', $additionalPhone);
    
                    $result['additional_number_sent'] =
                        $additionalWhatsApp['sent'] ?? false;
    
                } catch (\Throwable $exception) {
    
                    $reference = (string)
                        \Illuminate\Support\Str::uuid();
    
                    \Log::error(
                        'Attendance notification failed.',
                        [
                            'manager_id' => $manager->id,
                            'reference' => $reference,
                            'exception' => $exception,
                        ]
                    );
    
                    $result['error_reference'] = $reference;
    
                    $result['message'] =
                        $exception instanceof \RuntimeException
                        && !(
                            $exception instanceof
                            \Illuminate\Database\QueryException
                        )
                            ? $exception->getMessage()
                            : 'Unable to send attendance report. Check server log.';
    
                } finally {
    
                    /*
                    |--------------------------------------------------------------------------
                    | Delete Local PDF After All Sends
                    |--------------------------------------------------------------------------
                    */
    
                    if (
                        $pdfPath !== null &&
                        is_file($pdfPath)
                    ) {
    
                        $result['pdf_deleted'] =
                            \Illuminate\Support\Facades\File::delete(
                                $pdfPath
                            );
    
                        if (!$result['pdf_deleted']) {
    
                            \Log::error(
                                'Unable to delete attendance PDF.',
                                [
                                    'path' => $pdfPath,
                                ]
                            );
                        }
                    }
                }
    
                $results[] = $result;
            }
    
            /*
            |--------------------------------------------------------------------------
            | Final Summary
            |--------------------------------------------------------------------------
            */
    
            $sent = count(array_filter(
                $results,
                function ($result) {
                    return $result['sent'];
                }
            ));
    
            $additionalSent = count(array_filter(
                $results,
                function ($result) {
                    return $result['additional_number_sent'];
                }
            ));
    
            return response()->json([
                'success' => $sent === count($results),
    
                'message' => 'Attendance notification processing completed.',
    
                'attendance_date' => $today,
    
                'total_managers' => count($results),
    
                'sent' => $sent,
    
                'failed' => count($results) - $sent,
    
                'additional_number' => $additionalPhone,
    
                'additional_number_sent' => $additionalSent,
    
                'additional_number_failed' =>
                    count($results) - $additionalSent,
    
                'data' => $results,
            ]);
    
        } catch (\Throwable $exception) {
    
            report($exception);
    
            return response()->json([
                'success' => false,
                'message' =>
                    'Unable to prepare attendance notifications. Check server log.',
            ], 500);
        }
    }

    public function staffAttendance(Request $request)
    {
        $user = $request->user();
        abort_unless($user && in_array((int) $user->id, [169, 180, 25606, 27604], true), 403);
        $canViewAllWarehouses = (int) $user->id === 27604;
        abort_unless($canViewAllWarehouses || $user->warehouse_id, 403, 'No warehouse is assigned to your account.');
        $employees = Employee::query()->when(!$canViewAllWarehouses, function ($query) use ($user) {
            $query->where('warehouse', $user->warehouse_id);
        })
            ->select('id', 'name', 'type', 'warehouse')->orderBy('name')->get();
        $filters = $request->validate([
            'emp_id' => ['nullable', 'integer', 'min:1'],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
        $month = $filters['month'] ?? now('Asia/Kolkata')->format('Y-m');
        $openEmployeeId = $filters['emp_id'] ?? null;
        if ($openEmployeeId) {
            abort_unless($employees->contains('id', (int) $openEmployeeId), 403, 'This employee is not available within your attendance access.');
        }
        $warehouses = $canViewAllWarehouses ? DB::table('warehouses')->where('active','1')->orderBy('name')->get(['id', 'name']) : collect();
        return view('backend.staff.staffAttendanceTable', compact('employees', 'month', 'warehouses', 'canViewAllWarehouses', 'openEmployeeId'));
    }

    public function getStaffAttendanceBySearch(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && in_array((int) $user->id, [169, 180, 25606, 27604], true), 403);
        $canViewAllWarehouses = (int) $user->id === 27604;
        abort_unless($canViewAllWarehouses || $user->warehouse_id, 403, 'No warehouse is assigned to your account.');
        $validated = $request->validate([
            'emp_id' => ['required', 'integer', 'min:1'],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
        $month = $validated['month'] ?? now('Asia/Kolkata')->format('Y-m');
        $start = \Carbon\Carbon::createFromFormat('!Y-m', $month, 'Asia/Kolkata');
        $end = $start->copy()->addMonth()->toDateString();
        $employee = Employee::with(['attendances' => function ($query) use ($start, $end) {
            $query->where('attendance_date', '>=', $start->toDateString())
                ->where('attendance_date', '<', $end)
                ->select('id', 'emp_id', 'attendance_date', 'punch_time', 'status')
                ->orderByDesc('id');
        }])->when(!$canViewAllWarehouses, function ($query) use ($user) {
            $query->where('warehouse', $user->warehouse_id);
        })
            ->select('id', 'name', 'type', 'warehouse')->findOrFail($validated['emp_id']);
        $records = $employee->attendances->unique(function ($record) {
            return $record->attendance_date->format('Y-m-d');
        })->map(function ($record) {
            return [
                'date' => $record->attendance_date->format('Y-m-d'),
                'punch_time' => $record->getRawOriginal('punch_time'),
                'status' => $record->status,
            ];
        })->values();
        return response()->json([
            'success' => true, 'month' => $month,
            'employee' => ['id' => $employee->id, 'name' => $employee->name],
            'attendance' => $records,
        ]);
    }

    public function staffAttendanceEditByHeadManager(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && in_array((int) $user->id, [169, 180, 25606, 27604], true), 403);
        $canViewAllWarehouses = (int) $user->id === 27604;
        abort_unless($canViewAllWarehouses || $user->warehouse_id, 403, 'No warehouse is assigned to your account.');
        $validated = $request->validate([
            'emp_id' => ['required', 'integer', 'min:1'],
            'attendance_date' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', 'in:present,absent,weekly_off,holiday,delete'],
        ]);
        $employee = Employee::query()->when(!$canViewAllWarehouses, function ($query) use ($user) {
            $query->where('warehouse', $user->warehouse_id);
        })->findOrFail($validated['emp_id']);
        try {
            $record = DB::transaction(function () use ($employee, $validated, $user, $canViewAllWarehouses) {
                // Match the manager lock used by admin punches before locking the employee.
                if ($employee->superior_id) {
                    Employee::whereKey($employee->superior_id)->lockForUpdate()->first();
                }
                $employee = Employee::query()->when(!$canViewAllWarehouses, function ($query) use ($user) {
            $query->where('warehouse', $user->warehouse_id);
        })
                    ->whereKey($employee->id)->lockForUpdate()->firstOrFail();
                if ($validated['status'] === 'delete') {
                    // Clear only this employee's attendance on the selected date.
                    Attendance::where('emp_id', $employee->id)
                        ->whereDate('attendance_date', $validated['attendance_date'])->delete();
                    return null;
                }
                $record = Attendance::where('emp_id', $employee->id)
                    ->whereDate('attendance_date', $validated['attendance_date'])
                    ->orderByDesc('id')->lockForUpdate()->first();
                if (!$record) {
                    $record = new Attendance();
                    $record->emp_id = $employee->id;
                    $record->user_id = $employee->user_id
                        ?: Employee::whereKey($employee->superior_id)->value('user_id')
                        ?: $user->id;
                    $record->attendance_date = $validated['attendance_date'];
                    // The attendances table stores latitude in the legacy `lattidue` column.
                    $record->lattidue = null;
                    $record->longitude = null;
                }
                $record->status = $validated['status'];
                $record->punch_time = $validated['status'] === 'present'
                    ? now('Asia/Kolkata')->format('Y-m-d H:i:s') : null;
                $record->punch_source = 'admin';
                if (!$record->save()) {
                    throw new \RuntimeException('Attendance save was cancelled.');
                }
                return $record;
            });
            return response()->json(['success' => true, 'message' => $validated['status'] === 'delete' ? 'Attendance deleted successfully.' : 'Attendance saved successfully.', 'data' => $record]);
        } catch (\Throwable $exception) {
            report($exception);
            return response()->json(['success' => false, 'message' => 'Unable to update attendance. Check the server log.'], 500);
        }
    }

    public function staffAttendanceMarkMonth(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && in_array((int) $user->id, [169, 180, 25606, 27604], true), 403);
        $allWarehouses = (int) $user->id === 27604;
        abort_unless($allWarehouses || $user->warehouse_id, 403, 'No warehouse is assigned to your account.');
        $data = $request->validate([
            'emp_id' => ['required', 'integer', 'min:1'],
            'month' => ['required', 'date_format:Y-m'],
            'status' => ['required', 'in:present,absent,delete'],
            'confirm_remove' => $request->input('status') === 'delete' ? ['required', 'accepted'] : ['nullable'],
        ]);
        $now = now('Asia/Kolkata');
        $start = \Carbon\Carbon::createFromFormat('!Y-m', $data['month'], 'Asia/Kolkata');
        if ($start->gt($now)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['month' => ['Future months cannot be marked.']]);
        }
        $end = $start->copy()->endOfMonth()->startOfDay();
        if ($end->gt($now)) $end = $now->copy()->startOfDay();
        $employee = Employee::query()->when(!$allWarehouses, function ($query) use ($user) {
            $query->where('warehouse', $user->warehouse_id);
        })->findOrFail($data['emp_id']);
        try {
            $count = DB::transaction(function () use ($employee, $user, $allWarehouses, $data, $start, $end, $now) {
                if ($employee->superior_id) Employee::whereKey($employee->superior_id)->lockForUpdate()->first();
                $employee = Employee::query()->when(!$allWarehouses, function ($query) use ($user) {
                    $query->where('warehouse', $user->warehouse_id);
                })->whereKey($employee->id)->lockForUpdate()->firstOrFail();
                $userId = $employee->user_id
                    ?: Employee::whereKey($employee->superior_id)->value('user_id') ?: $user->id;
                $count = 0;
                for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
                    if ($day->isSunday()) continue;
                    if ($data['status'] === 'delete') {
                        $removed = Attendance::where('emp_id', $employee->id)
                            ->whereDate('attendance_date', $day->toDateString())->delete();
                        if ($removed > 0) $count++;
                        continue;
                    }
                    $record = Attendance::where('emp_id', $employee->id)
                        ->whereDate('attendance_date', $day->toDateString())
                        ->orderByDesc('id')->lockForUpdate()->first();
                    if (!$record) {
                        $record = new Attendance();
                        $record->emp_id = $employee->id;
                        $record->user_id = $userId;
                        $record->attendance_date = $day->toDateString();
                        // $record->location_accuracy = null;
                    }
                    $record->status = $data['status'];
                    // Same punch convention as individual admin edits.
                    $record->punch_time = $data['status'] === 'present' ? $now->format('Y-m-d H:i:s') : null;
                    $record->punch_source = 'admin';
                    if (!$record->save()) throw new \RuntimeException('Attendance save was cancelled.');
                    $count++;
                }
                return $count;
            });
            return response()->json([
                'success' => true, 'message' => $data['status'] === 'delete'
                    ? 'Attendance removed for '.$count.' days in '.$data['month'].'.'
                    : $count.' days marked '.$data['status'].' for '.$data['month'].'.',
                'days_updated' => $count, 'from' => $start->toDateString(), 'through' => $end->toDateString(),
            ]);
        } catch (\Throwable $exception) {
            report($exception);
            return response()->json(['success' => false, 'message' => 'Unable to update monthly attendance. No changes were saved.'], 500);
        }
    }

    public function employeeMaster(Request $request)
    {
        if ($request->has('advance_master_id')) {
            $data = $request->validate([
                'advance_master_id' => ['required', 'integer', 'min:1'],
            ]);
    
            $master = EmployeeSalaryMaster::findOrFail(
                $data['advance_master_id']
            );
    
            return response()->json([
                'advances' => EmployeeAdvance::where(
                    'employee_id',
                    $master->id
                )
                    ->orderByDesc('id')
                    ->get([
                        'id',
                        'advance_date',
                        'advance_amount',
                        'monthly_deduction',
                        'amount_deducted',
                        'status',
                    ]),
            ]);
        }
    
        if ($request->has('salary_master_id')) {
            return $this->employeeSalaryPreview($request);
        }
    
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
    
            'sort' => [
                'nullable',
                'in:name_asc,name_desc,salary_asc,salary_desc',
            ],
    
            'salary_month' => [
                'nullable',
                'date_format:Y-m',
            ],
    
            'branch_id' => [
                'nullable',
                'integer',
            ],
    
            'role_id' => [
                'nullable',
                'string',
                'max:100',
            ],
    
            'salary_status' => [
                'nullable',
                'in:all,unfinalized,ready_to_export,exported',
            ],
        ]);
    
        $search = trim($validated['search'] ?? '');
    
        $sort = $validated['sort']
            ?? 'name_asc';
    
        $month = $validated['salary_month']
            ?? now('Asia/Kolkata')->format('Y-m');
    
        $branchId = $validated['branch_id']
            ?? null;
    
        $roleId = $validated['role_id']
            ?? null;
    
        $salaryStatus = $validated['salary_status']
            ?? 'unfinalized';
    
        [$salaryYear, $salaryMonthNumber] = explode('-', $month);
    
        /*
        |--------------------------------------------------------------------------
        | Base Query
        |--------------------------------------------------------------------------
        */
    
        $query = EmployeeSalaryMaster::query()
            ->leftJoin(
                'employees',
                'employees.id',
                '=',
                'employee_salary_masters.employee_id'
            )
            ->leftJoin(
                'warehouses',
                'warehouses.id',
                '=',
                'employees.warehouse'
            )
            ->leftJoin(
                'employee_monthly_salaries',
                function ($join) use ($salaryYear, $salaryMonthNumber) {
                    $join->on(
                        'employee_monthly_salaries.employee_id',
                        '=',
                        'employee_salary_masters.id'
                    )
                        ->where(
                            'employee_monthly_salaries.salary_year',
                            '=',
                            $salaryYear
                        )
                        ->where(
                            'employee_monthly_salaries.salary_month',
                            '=',
                            $salaryMonthNumber
                        )
                        // Match the latest finalized record used by employeeSalaryPreview().
                        ->whereRaw("
                            employee_monthly_salaries.id = (
                                SELECT MAX(ems.id)
                                FROM employee_monthly_salaries AS ems
                                WHERE ems.employee_id = employee_salary_masters.id
                                  AND ems.salary_year = employee_monthly_salaries.salary_year
                                  AND ems.salary_month = employee_monthly_salaries.salary_month
                                  AND (
                                      ems.finalized_at IS NOT NULL
                                      OR LOWER(ems.status) IN ('finalized', 'paid')
                                      OR LOWER(ems.payment_status) = 'paid'
                                  )
                            )
                        ");
                }
            )
            ->select([
                'employee_salary_masters.*',
                DB::raw("
                    CASE
                        WHEN employees.id IS NOT NULL
                            AND employees.name IS NOT NULL
                            AND employees.name != ''
                        THEN employees.name
                        ELSE employee_salary_masters.employee_name
                    END as employee_name
                "),
                'employees.warehouse as employee_branch_id',
                DB::raw("
                    CASE
                        WHEN employees.id IS NOT NULL
                            AND employees.type IS NOT NULL
                            AND employees.type != ''
                        THEN employees.type
                        ELSE employee_salary_masters.role_id
                    END as employee_role
                "),
                'warehouses.name as branch_name',
                'employee_monthly_salaries.id as monthly_salary_id',
                'employee_monthly_salaries.final_salary as finalized_salary',
                'employee_monthly_salaries.status as monthly_salary_status',
                'employee_monthly_salaries.is_exported',
                'employee_monthly_salaries.exported_at',
        ]);
    
        /*
        |--------------------------------------------------------------------------
        | Search
        |--------------------------------------------------------------------------
        */
    
        if ($search !== '') {
            $query->where(function ($query) use ($search) {
                $query->where(
                    'employees.name',
                    'like',
                    '%' . $search . '%'
                )
                    ->orWhere(
                        'employee_salary_masters.bank_account_no',
                        'like',
                        '%' . $search . '%'
                    )
                    ->orWhere(
                        'employee_salary_masters.ifsc_code',
                        'like',
                        '%' . $search . '%'
                    )
                    ->orWhere(
                        'employee_salary_masters.remarks',
                        'like',
                        '%' . $search . '%'
                    );
            });
        }
    
        /*
        |--------------------------------------------------------------------------
        | Branch Filter
        |--------------------------------------------------------------------------
        */
    
        if ($branchId) {
            $query->where(
                'employees.warehouse',
                $branchId
            );
        }
        /*
        |--------------------------------------------------------------------------
        | Role Filter
        |--------------------------------------------------------------------------
        */
    
        if ($roleId) {
            $query->where(
                'employees.type',
                $roleId
            );
        }
    
        /*
        |--------------------------------------------------------------------------
        | Salary Status Filter
        |--------------------------------------------------------------------------
        */

        switch ($salaryStatus) {
            case 'unfinalized':
                $query->whereNull('employee_monthly_salaries.id');
                break;

            case 'ready_to_export':
                $query->whereNotNull('employee_monthly_salaries.id')
                    ->where(function ($query) {
                        $query->whereNull('employee_monthly_salaries.is_exported')
                            ->orWhere('employee_monthly_salaries.is_exported', 0);
                    });
                break;

            case 'exported':
                $query->whereNotNull('employee_monthly_salaries.id')
                    ->where('employee_monthly_salaries.is_exported', 1);
                break;
        }

        /*
        |--------------------------------------------------------------------------
        | Sort
        |--------------------------------------------------------------------------
        */
    
        switch ($sort) {
            case 'name_desc':
                $query->orderBy(
                    'employees.name',
                    'desc'
                );
                break;
    
            case 'salary_asc':
                $query->orderByRaw(
                    'employee_monthly_salaries.final_salary IS NULL ASC'
                )
                    ->orderBy(
                        'employee_monthly_salaries.final_salary',
                        'asc'
                    );
                break;
    
            case 'salary_desc':
                $query->orderByRaw(
                    'employee_monthly_salaries.final_salary IS NULL ASC'
                )
                    ->orderBy(
                        'employee_monthly_salaries.final_salary',
                        'desc'
                    );
                break;
    
            case 'name_asc':
            default:
                $query->orderBy(
                    'employees.name',
                    'asc'
                );
                break;
        }
    
        /*
        |--------------------------------------------------------------------------
        | Total Payable
        |--------------------------------------------------------------------------
        */
    
        $totalPayablePaise = 0;
        $salaryBaselinePaise = [];
    
        $masterIdsQuery = clone $query;
    
        $masterIdsQuery
            ->reorder()
            ->select([
                'employee_salary_masters.id',
            ])
            ->orderBy('employee_salary_masters.id')
            ->chunkById(
                100,
                function ($masters) use (
                    $month,
                    &$totalPayablePaise,
                    &$salaryBaselinePaise
                ) {
                    foreach ($masters as $master) {
                        $preview = $this
                            ->employeeSalaryPreview(
                                new Request([
                                    'salary_master_id' => $master->id,
                                    'month' => $month,
                                ])
                            )
                            ->getData(true);
    
                        if (
                            empty($preview['success']) ||
                            empty($preview['salary'])
                        ) {
                            continue;
                        }
    
                        $paise = (int) round(
                            (float) str_replace(
                                ',',
                                '',
                                $preview['salary']['final_salary']
                            ) * 100
                        );
    
                        $salaryBaselinePaise[
                            $master->id
                        ] = $paise;
    
                        $totalPayablePaise += $paise;
                    }
                },
                'employee_salary_masters.id',
                'id'
            );
    
        /*
        |--------------------------------------------------------------------------
        | Paginate
        |--------------------------------------------------------------------------
        */
    
        $employees = $query
            ->orderBy(
                'employee_salary_masters.id'
            )
            ->paginate(50)
            ->appends([
                'search' => $search,
                'sort' => $sort,
                'salary_month' => $month,
                'branch_id' => $branchId,
                'role_id' => $roleId,
                'salary_status' => $salaryStatus,
            ]);
    
        /*
        |--------------------------------------------------------------------------
        | Advance Employee List
        |--------------------------------------------------------------------------
        */
    
        $advanceEmployees = EmployeeSalaryMaster::query()
            ->leftJoin(
                'employees',
                'employees.id',
                '=',
                'employee_salary_masters.employee_id'
            )
            ->select([
                'employee_salary_masters.id',
                'employee_salary_masters.employee_id',
                'employees.name as employee_name',
            ])
            ->orderBy(
                'employees.name'
            )
            ->get();
    
        /*
        |--------------------------------------------------------------------------
        | Salary Sources
        |--------------------------------------------------------------------------
        */
    
        $salarySourceNames = EmployeeSalaryMaster::whereNotNull(
            'salary_src_name'
        )
            ->where(
                'salary_src_name',
                '<>',
                ''
            )
            ->select(
                'salary_src_name'
            )
            ->groupBy(
                'salary_src_name'
            )
            ->orderBy(
                'salary_src_name'
            )
            ->pluck(
                'salary_src_name'
            );
    
        $branches = Warehouse::where('active', 1)
            ->orderBy('name')
            ->get();
        
        $roles = Employee::whereNotNull('type')
            ->where('type', '<>', '')
            ->select('type')
            ->distinct()
            ->orderBy('type')
            ->pluck('type');
    
        return view(
            'backend.staff.employeeMaster',
            compact(
                'employees',
                'search',
                'sort',
                'month',
                'branchId',
                'roleId',
                'salaryStatus',
                'advanceEmployees',
                'salarySourceNames',
                'totalPayablePaise',
                'salaryBaselinePaise',
                'branches',
                'roles'
            )
        );
    }

    public function advancePayment(Request $request): JsonResponse
    {
        $data = $request->validate([
            // This screen stores the salary-master ID in employee_advances.employee_id.
            'employee_id' => ['required', 'integer', 'min:1'],
            'advance_id' => ['nullable', 'integer', 'min:1'],
            'advance_amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'monthly_deduction' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
        ]);
        $advance = DB::transaction(function () use ($data) {
            $master = EmployeeSalaryMaster::whereKey($data['employee_id'])->lockForUpdate()->firstOrFail();
            $advance = !empty($data['advance_id'])
                ? EmployeeAdvance::where('employee_id', $master->id)->whereKey($data['advance_id'])->lockForUpdate()->firstOrFail()
                : new EmployeeAdvance();
            $amount = (int) round((float) $data['advance_amount'] * 100);
            $deducted = (int) round((float) ($advance->amount_deducted ?? 0) * 100);
            if ($amount < $deducted) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'advance_amount' => ['Advance amount cannot be less than the amount already recovered.'],
                ]);
            }
            if ((int) round((float) $data['monthly_deduction'] * 100) > $amount) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'monthly_deduction' => ['Monthly deduction cannot exceed the advance amount.'],
                ]);
            }
            if (!$advance->exists) {
                $advance->employee_id = $master->id;
                $advance->advance_date = now('Asia/Kolkata')->toDateString();
                $advance->amount_deducted = '0.00';
            }
            $advance->advance_amount = number_format($amount / 100, 2, '.', '');
            $advance->monthly_deduction = $data['monthly_deduction'];
            $advance->balance_amount = number_format(($amount - $deducted) / 100, 2, '.', '');
            $advance->status = $amount > $deducted ? 'active' : 'completed';
            if (!$advance->save()) {
                throw new \RuntimeException('Unable to save advance.');
            }
            return $advance;
        });
        return response()->json(['success' => true, 'message' => 'Advance saved successfully.', 'advance' => $advance]);
    }

    public function finalizeSalary(Request $request): JsonResponse
    {
        abort_unless($request->user(), 403);
        $data = $request->validate([
            'salary_master_id' => ['required', 'integer', 'min:1'],
            'month' => ['required', 'date_format:Y-m'],
            'attendance_salary' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'advance_deduction' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
        ]);
        $start = \Carbon\Carbon::createFromFormat('!Y-m', $data['month'], 'Asia/Kolkata');
        $salary = DB::transaction(function () use ($data, $start, $request) {
            // Salary-master IDs identify payroll and serialize salary/advance updates.
            $master = EmployeeSalaryMaster::whereKey($data['salary_master_id'])->lockForUpdate()->firstOrFail();
            $records = EmployeeMonthlySalary::where('employee_id', $master->id)
                ->where('salary_month', $start->month)->where('salary_year', $start->year)
                ->lockForUpdate()->get();
            foreach ($records as $record) {
                abort_if($this->salaryIsFinal($record), 409, 'Salary is already finalized or paid for this month.');
            }
            abort_if($records->count() > 1, 409, 'Multiple draft salaries exist for this month. Resolve them before finalizing.');
            $salary = $records->first() ?: new EmployeeMonthlySalary();
            $preview = $this->employeeSalaryPreview(new Request([
                'salary_master_id' => $master->id, 'month' => $data['month'],
            ]))->getData(true)['salary'];
            $attendance = (int) round((float) $data['attendance_salary'] * 100);
            $deduction = (int) round((float) $data['advance_deduction'] * 100);
            if ($deduction > $attendance) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'advance_deduction' => ['Advance deduction cannot exceed Get Salary.'],
                ]);
            }
            // Advances on this screen reference the salary-master ID.
            $advances = EmployeeAdvance::where('employee_id', $master->id)
                ->where('advance_date', '<', $start->copy()->addMonth()->toDateString())
                ->orderBy('advance_date')->orderBy('id')->lockForUpdate()->get();
            $plan = $this->salaryAdvancePlan($advances, $deduction);
            foreach ($advances as $advance) {
                $recovery = $plan['allocations'][$advance->id] ?? 0;
                if ($recovery === 0) continue;
                $recovered = max(0, (int) round((float) $advance->amount_deducted * 100)) + $recovery;
                $principal = max(0, (int) round((float) $advance->advance_amount * 100));
                $advance->amount_deducted = number_format($recovered / 100, 2, '.', '');
                $advance->balance_amount = number_format(max(0, $principal - $recovered) / 100, 2, '.', '');
                $advance->status = $principal > $recovered ? 'active' : 'completed';
                if (!$advance->save()) throw new \RuntimeException('Advance recovery could not be saved.');
            }
            $salary->fill([
                'employee_id' => $master->id,
                'salary_month' => $start->month, 'salary_year' => $start->year,
                'monthly_salary' => $master->monthly_salary,
                'total_working_days' => is_numeric($preview['twd']) ? $preview['twd'] : 0,
                'total_present_days' => is_numeric($preview['tdp']) ? $preview['tdp'] : 0,
                'attendance_salary' => number_format($attendance / 100, 2, '.', ''),
                'advance_balance_before' => number_format($plan['balance'] / 100, 2, '.', ''),
                'advance_deduction' => number_format($deduction / 100, 2, '.', ''),
                'final_salary' => number_format(($attendance - $deduction) / 100, 2, '.', ''),
                'status' => 'finalized', 'finalized_at' => now('Asia/Kolkata'),
                'finalized_by' => $request->user()->id, 'payment_status' => 'pending', 'payment_date' => null,
            ]);
            if (!$salary->save()) throw new \RuntimeException('Salary could not be saved.');
            return $salary;
        });
        return response()->json(['success' => true, 'message' => 'Salary finalized successfully.', 'salary_id' => $salary->id]);
    }

    public function exportSalary(Request $request)
    {
        abort_unless($request->user(), 403);

        /*
        |--------------------------------------------------------------------------
        | Salary Source Bank Account Mapping
        |--------------------------------------------------------------------------
        */

        $debitAccounts = [
            'Ace Tools Pvt Ltd' => '235605001202',
            'HATIMI EXIM'      => '82805002818',
            'BMI EXIM'         => '82805002906',
        ];

        /*
        |--------------------------------------------------------------------------
        | Request Validation
        |--------------------------------------------------------------------------
        */

        $data = $request->validate([
            'salary_src_name' => [
                'required',
                'string',
                \Illuminate\Validation\Rule::in(
                    array_keys($debitAccounts)
                ),
            ],

            'export_month' => [
                'required',
                'date_format:Y-m',
            ],

            'employee_ids' => [
                'required',
                'array',
                'min:1',
                'max:10000',
            ],

            'employee_ids.*' => [
                'required',
                'integer',
                'min:1',
                'distinct',
            ],
        ]);

        /*
        |--------------------------------------------------------------------------
        | Selected Debit Account
        |--------------------------------------------------------------------------
        | All selected employees will use this debit account.
        */

        $debitAccount = $debitAccounts[$data['salary_src_name']];

        $start = \Carbon\Carbon::createFromFormat(
            '!Y-m',
            $data['export_month'],
            'Asia/Kolkata'
        );

        /*
        |--------------------------------------------------------------------------
        | Selected Salary Master IDs
        |--------------------------------------------------------------------------
        | Employees from any Salary Src Name are allowed.
        */

        $selectedMasterIds = collect($data['employee_ids'])
            ->map(function ($id) {
                return (int) $id;
            })
            ->unique()
            ->values()
            ->all();

        /*
        |--------------------------------------------------------------------------
        | Get Selected Salary Masters
        |--------------------------------------------------------------------------
        */

        $masters = EmployeeSalaryMaster::query()
            ->whereIn('id', $selectedMasterIds)
            ->get()
            ->keyBy('id');

        /*
        |--------------------------------------------------------------------------
        | Validate Selected Employees
        |--------------------------------------------------------------------------
        */

        foreach ($selectedMasterIds as $id) {
            if (!$masters->has($id)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'employee_ids' => [
                        'Invalid salary master ID: ' . $id . '.',
                    ],
                ]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Get Finalized Salaries
        |--------------------------------------------------------------------------
        */

        $salaries = EmployeeMonthlySalary::whereIn(
            'employee_id',
            $selectedMasterIds
        )
            ->where('salary_year', $start->year)
            ->where('salary_month', $start->month)
            ->whereIn('status', [
                'finalized',
                'paid',
            ])
            ->orderBy('employee_id')
            ->orderBy('id')
            ->get();

        if ($salaries->isEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'Month Alert' => [
                    'No finalized salaries match the selected employees and salary month.',
                ],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Check All Selected Employees Are Finalized
        |--------------------------------------------------------------------------
        */

        $finalizedMasterIds = $salaries
            ->pluck('employee_id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->unique();

        $notFinalized = collect($selectedMasterIds)
            ->diff($finalizedMasterIds);

        if ($notFinalized->isNotEmpty()) {
            $names = $notFinalized
                ->map(function ($id) use ($masters) {
                    return $masters->get($id)
                        ? $masters->get($id)->employee_name
                        : '#' . $id;
                })
                ->implode(', ');

            throw \Illuminate\Validation\ValidationException::withMessages([
                'employee_ids' => [
                    'These employees are yet to be finalized: ' . $names,
                ],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Initialize CSV Data
        |--------------------------------------------------------------------------
        */

        $exportedAt = now('Asia/Kolkata');

        $rows = [];
        $errors = [];

        /*
        |--------------------------------------------------------------------------
        | Build CSV
        |--------------------------------------------------------------------------
        */

        foreach ($salaries as $salary) {

            $master = $masters->get($salary->employee_id);

            if (!$master) {
                continue;
            }

            $employeeName = trim(
                (string) $master->employee_name
            );

            /*
            |--------------------------------------------------------------------------
            | Employee Bank Details
            |--------------------------------------------------------------------------
            | DEBIT_ACC_NO comes from the selected Salary Src Name.
            | Other bank details come from the individual salary master.
            */

            $bank = [
                'PYMT_PROD_TYPE_CODE' => trim(
                    (string) $master->pymt_prod_type_code
                ),

                'PYMT_MODE' => trim(
                    (string) $master->pymt_mode
                ),

                'DEBIT_ACC_NO' => $debitAccount,

                'BNF_NAME' => trim(
                    (string) $master->employee_name
                ),

                'BENE_ACC_NO' => trim(
                    (string) $master->bank_account_no
                ),

                'BENE_IFSC' => trim(
                    (string) $master->ifsc_code
                ),
            ];

            /*
            |--------------------------------------------------------------------------
            | Validate Bank Account Numbers
            |--------------------------------------------------------------------------
            */

            foreach (['DEBIT_ACC_NO', 'BENE_ACC_NO'] as $field) {

                if (
                    $bank[$field] !== '' &&
                    !preg_match('/^[0-9]+$/', $bank[$field])
                ) {
                    $errors[] = $employeeName
                        . ': invalid numeric account number in '
                        . $field;
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Validate Required Bank Details
            |--------------------------------------------------------------------------
            */

            foreach ($bank as $field => $value) {

                if ($value === '') {
                    $errors[] = $employeeName
                        . ' (#'
                        . $master->id
                        . '): missing '
                        . $field
                        . '.';
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Validate Final Salary
            |--------------------------------------------------------------------------
            */

            if (
                !is_numeric($salary->final_salary) ||
                (float) $salary->final_salary < 0
            ) {
                $errors[] = $employeeName
                    . ': invalid final salary.';
            }

            /*
            |--------------------------------------------------------------------------
            | CSV Text Protection
            |--------------------------------------------------------------------------
            */

            $text = function ($value) {
                return preg_match('/^[\s]*[=+@-]/u', $value)
                    ? "'" . $value
                    : $value;
            };

            /*
            |--------------------------------------------------------------------------
            | Prepare CSV Row
            |--------------------------------------------------------------------------
            */

            $rows[] = [
                $text($bank['PYMT_PROD_TYPE_CODE']),

                $text($bank['PYMT_MODE']),

                $bank['DEBIT_ACC_NO'],

                $text($bank['BNF_NAME']),

                "'" . $bank['BENE_ACC_NO'],

                $text($bank['BENE_IFSC']),

                number_format(
                    (float) $salary->final_salary,
                    2,
                    '.',
                    ''
                ),

                $exportedAt->format('n/j/y'),

                'SALARY',
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Return Validation Errors
        |--------------------------------------------------------------------------
        */

        if ($errors) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'bank_details' => $errors,
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Mark Selected Salaries As Exported
        |--------------------------------------------------------------------------
        */

        $salaryIds = $salaries
            ->pluck('id')
            ->all();

        EmployeeMonthlySalary::whereIn('id', $salaryIds)
            ->update([
                'is_exported' => 1,
                'exported_at' => $exportedAt,
                'exported_by' => $request->user()->id,
            ]);

        /*
        |--------------------------------------------------------------------------
        | CSV Filename
        |--------------------------------------------------------------------------
        */

        $filename = 'Monthly_Salary_'
            . $start->format('F_Y')
            . '_'
            . $exportedAt->format('H_i_s')
            . '.csv';

        /*
        |--------------------------------------------------------------------------
        | Download CSV
        |--------------------------------------------------------------------------
        */

        return response()->streamDownload(
            function () use ($rows) {

                $output = fopen('php://output', 'w');

                fputcsv(
                    $output,
                    [
                        'PYMT_PROD_TYPE_CODE',
                        'PYMT_MODE',
                        'DEBIT_ACC_NO',
                        'BNF_NAME',
                        'BENE_ACC_NO',
                        'BENE_IFSC',
                        'AMOUNT',
                        'PYMT_DATE',
                        'REMARK',
                    ],
                    ',',
                    '"',
                    ''
                );

                foreach ($rows as $row) {
                    fputcsv(
                        $output,
                        $row,
                        ',',
                        '"',
                        ''
                    );
                }

                fclose($output);
            },
            $filename,
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]
        );
    }

    private function salaryIsFinal(EmployeeMonthlySalary $salary): bool
    {
        return $salary->finalized_at !== null
            || in_array(strtolower((string) $salary->status), ['finalized', 'paid'], true)
            || strtolower((string) $salary->payment_status) === 'paid';
    }

    private function salaryAdvancePlan($advances, int $deduction): array
    {
        $balance = 0;
        $remaining = $deduction;
        $balances = [];
        $allocations = [];
        foreach ($advances as $advance) {
            if (strtolower(trim((string) $advance->status)) !== 'active') continue;
            $outstanding = max(0, (int) round((float) $advance->advance_amount * 100)
                - max(0, (int) round((float) $advance->amount_deducted * 100)));
            $balance += $outstanding;
            $balances[$advance->id] = $outstanding;
            $scheduled = max(0, (int) round((float) $advance->monthly_deduction * 100));
            $allocations[$advance->id] = min($remaining, $outstanding, $scheduled);
            $remaining -= $allocations[$advance->id];
        }
        if ($deduction > $balance) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'advance_deduction' => ['Deduction exceeds the remaining eligible advance balance. Reload salary and review the amount.'],
            ]);
        }
        // Apply any manually increased deduction to outstanding advances, oldest first.
        foreach ($balances as $id => $outstanding) {
            $extra = min($remaining, $outstanding - $allocations[$id]);
            $allocations[$id] += $extra;
            $remaining -= $extra;
        }
        return ['balance' => $balance, 'allocations' => $allocations];
    }

    private function employeeSalaryPreview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'salary_master_id' => ['required', 'integer', 'min:1'],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
    
        $month = $validated['month'] ?? now('Asia/Kolkata')->format('Y-m');
    
        $start = \Carbon\Carbon::createFromFormat(
            '!Y-m',
            $month,
            'Asia/Kolkata'
        );
    
        $end = $start->copy()->addMonth();
    
        $master = EmployeeSalaryMaster::with('employee')
            ->findOrFail($validated['salary_master_id']);
    
        $hasEmployee = (int) $master->employee_id > 0
            && $master->employee !== null;
    
        $employeeName = $master->employee && !empty($master->employee->name)
            ? $master->employee->name
            : ($master->employee_name ?: '-');
    
        $advanceBalance = EmployeeAdvance::where(
            'employee_id',
            $master->id
        )->sum('balance_amount');
    
        $saved = EmployeeMonthlySalary::where(
            'employee_id',
            $master->id
        )
            ->where('salary_month', $start->month)
            ->where('salary_year', $start->year)
            ->orderByDesc('id')
            ->get()
            ->first(function ($record) {
                return $this->salaryIsFinal($record);
            });
    
        $workingDays = 0;
        $presentDays = 0;
        $absentDays = 0;
        $totalHoliDays = 0;
    
        if ($hasEmployee) {
            $records = Attendance::where(
                'emp_id',
                $master->employee_id
            )
                ->where(
                    'attendance_date',
                    '>=',
                    $start->toDateString()
                )
                ->where(
                    'attendance_date',
                    '<',
                    $end->toDateString()
                )
                ->orderByDesc('id')
                ->get()
                ->unique(function ($record) {
                    return $record->attendance_date->format('Y-m-d');
                })
                ->keyBy(function ($record) {
                    return $record->attendance_date->format('Y-m-d');
                });
    
            for (
                $date = $start->copy();
                $date->lt($end);
                $date->addDay()
            ) {
                $record = $records->get(
                    $date->toDateString()
                );
    
                // Use the same punch-time precedence as the attendance calendar.
                $status = $record ? strtolower(trim((string) $record->status)) : '';
                $present = $record && ($record->punch_time || $status === 'present');
                $absent = !$present && $status === 'absent';
                $holiday = !$present && $status === 'holiday';

                // Count recorded statuses for every date, even when it is a scheduled day off.
                if ($present) $presentDays++;
                if ($absent) $absentDays++;
                if ($holiday) $totalHoliDays++;

                $off = $date->isSunday() || $status === 'weekly_off';
                if (!$off || $present || $holiday) $workingDays++;

            }
        }
    

        if ($saved) {
            return response()->json([
                'success' => true,
                'month' => $month,
                'finalized' => true,
                'payment_status' => $saved->payment_status,
                'exported' => (bool) $saved->is_exported,
                'exported_at' => $saved->exported_at,
                'salary' => [
                    'employee' => $employeeName,
                    'role' => $master->employee && !empty($master->employee->type)
                        ? $master->employee->type
                        : ($master->role_id ?: '-'),
                    'monthly_salary' => number_format(
                        (float) $saved->monthly_salary,
                        2,
                        '.',
                        ','
                    ),
                    'twd' => $hasEmployee ? $workingDays : '-',
                    'tdp' => $hasEmployee ? $presentDays : '-',
                    'tda' => $hasEmployee ? $absentDays : '-',
                    'tdh' => $hasEmployee ? $totalHoliDays : '-',
                    'attendance_salary' => number_format(
                        (float) $saved->attendance_salary,
                        2,
                        '.',
                        ','
                    ),
                    'advance_deduction' => number_format(
                        (float) $saved->advance_deduction,
                        2,
                        '.',
                        ','
                    ),
                    'advance_balance' => number_format(
                        (float) $advanceBalance,
                        2,
                        '.',
                        ','
                    ),
                    'final_salary' => number_format(
                        (float) $saved->final_salary,
                        2,
                        '.',
                        ','
                    ),
                ],
            ]);
        }
    
        $salaryPaise = (int) round(
            (float) $master->monthly_salary * 100
        );
    
        $attendancePaise = !$hasEmployee
            ? $salaryPaise
            : (
                $workingDays > 0
                    ? (int) round(
                        $salaryPaise
                        * ($presentDays + $totalHoliDays)
                        / $workingDays
                    )
                    : 0
            );
    
        $deductionPaise = 0;
    
        $advances = EmployeeAdvance::where(
            'employee_id',
            $master->id
        )
            ->where(
                'advance_date',
                '<',
                $end->toDateString()
            )
            ->get();
    
        foreach ($advances as $advance) {
            if (
                strtolower(
                    trim(
                        (string) $advance->status
                    )
                ) !== 'active'
            ) {
                continue;
            }
    
            $advancePaise = max(
                0,
                (int) round(
                    (float) $advance->advance_amount * 100
                )
            );
    
            $recoveredPaise = max(
                0,
                (int) round(
                    (float) $advance->amount_deducted * 100
                )
            );
    
            $balance = max(
                0,
                $advancePaise - $recoveredPaise
            );
    
            $monthlyDeduction = max(
                0,
                (int) round(
                    (float) $advance->monthly_deduction * 100
                )
            );
    
            $deductionPaise += min(
                $balance,
                $monthlyDeduction
            );
        }
    
        return response()->json([
            'success' => true,
            'month' => $month,
            'finalized' => false,
            'payment_status' => null,
            'exported' => false,
            'exported_at' => null,
            'salary' => [
                'employee' => $employeeName,
                'role' => ($master->employee->type ?? null) ?: '-',
                'monthly_salary' => number_format(
                    $salaryPaise / 100,
                    2,
                    '.',
                    ','
                ),
                'twd' => $hasEmployee
                    ? $workingDays
                    : '-',
                'tdp' => $hasEmployee
                    ? $presentDays
                    : '-',
                'tda' => $hasEmployee
                    ? $absentDays
                    : '-',
                'tdh' => $hasEmployee
                    ? $totalHoliDays
                    : '-',
                'attendance_salary' => number_format(
                    $attendancePaise / 100,
                    2,
                    '.',
                    ','
                ),
                'advance_deduction' => number_format(
                    $deductionPaise / 100,
                    2,
                    '.',
                    ','
                ),
                'advance_balance' => number_format(
                    (float) $advanceBalance,
                    2,
                    '.',
                    ','
                ),
                'final_salary' => number_format(
                    ($attendancePaise - $deductionPaise) / 100,
                    2,
                    '.',
                    ','
                ),
            ],
        ]);
    }
    
    public function updateEmployeeSalaryBankDetails(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'salary_master_id' => [
                'required',
                'integer',
                'exists:employee_salary_masters,id',
            ],
            'bank_account_no' => [
                'required',
                'string',
                'max:50',
            ],
            'ifsc_code' => [
                'required',
                'string',
                'max:20',
            ],
        ]);
    
        $master = EmployeeSalaryMaster::findOrFail(
            $validated['salary_master_id']
        );
    
        $master->update([
            'bank_account_no' => trim(
                $validated['bank_account_no']
            ),
            'ifsc_code' => strtoupper(
                preg_replace(
                    '/\s+/',
                    '',
                    trim($validated['ifsc_code'])
                )
            ),
        ]);
    
        return response()->json([
            'success' => true,
            'message' => 'Employee bank details updated successfully.',
            'data' => [
                'bank_account_no' => $master->bank_account_no,
                'ifsc_code' => $master->ifsc_code,
            ],
        ]);
    }
}
