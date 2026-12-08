@extends('backend.layouts.app')

@section('content')
  <style>
    table.expense-list-table { width: 100% !important; min-width: 100% !important; table-layout: auto; }
    tr.expense-history-row.collapse.show { display: table-row !important; }
    .expense-history-table thead th { background-color: #5faaf4; color: #fff; }
  </style>

  <div class="aiz-titlebar text-left mt-2 mb-3">
    <div class="d-flex justify-content-between align-items-center"><h1 class="h3">{{ translate('Other Expenses') }}</h1><button type="button" class="btn btn-info" data-toggle="modal" data-target="#addOtherExpense">{{ translate('Add Other Expenses') }}</button></div>
  </div>

  @if(session('success'))
    <div class="alert alert-success alert-dismissible fade show" role="alert">{{ session('success') }}<button type="button" class="close" data-dismiss="alert"><span>&times;</span></button></div>
  @endif
  @if(session('error'))
    <div class="alert alert-danger alert-dismissible fade show" role="alert">{{ session('error') }}<button type="button" class="close" data-dismiss="alert"><span>&times;</span></button></div>
  @endif
  @if($errors->any())
    <div class="alert alert-danger">{{ $errors->first() }}</div>
  @endif

  <div class="card mt-3">
    <div class="card-body">
      <form id="otherExpenseExportForm" action="{{ route('admin.exportOthersExpenseList') }}" method="POST" class="form-inline">
        @csrf
        <label for="otherExpenseExportCompany" class="mr-2">{{ translate('Company') }}</label>
        <select id="otherExpenseExportCompany" name="other_expense_company" class="form-control mr-2" required>
          @foreach($otherExpenseCompanyNames as $companyName)
            <option value="{{ $companyName }}" @if($loop->first) selected @endif>{{ $companyName }}</option>
          @endforeach
        </select>

        <label for="otherExpenseExportMonth" class="mr-2">{{ translate('Expense Month') }}</label>
        <input type="month" id="otherExpenseExportMonth" name="other_expense_month"
          value="{{ $otherExpenseExportMonth }}" class="form-control mr-2" required>

        <button type="submit" class="btn btn-primary" id="otherExpenseExportButton">
          {{ translate('Export Other Expenses CSV') }}
        </button>
        <span id="otherExpenseExportCount" class="ml-2 text-muted">
          {{ translate('All matching expenses will be exported') }}
        </span>
      </form>
      <div id="otherExpenseExportMessage" class="mt-2" role="status" aria-live="polite"></div>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><h5 class="mb-0 h6">{{ translate('Other Expenses') }}</h5></div>
    <div class="card-body">
      <form method="get" action="{{ route('admin.otherExpenseList') }}" class="mb-4">
        <div class="row gutters-5 align-items-end">
          <div class="col-md-3"><label for="search">{{ translate('Search') }}</label><input type="text" class="form-control" id="search" name="search" value="{{ request('search') }}" placeholder="{{ translate('Vendor, reference or ID') }}"></div>
          <div class="col-md-2"><label for="date_from">{{ translate('Date From') }}</label><input type="date" class="form-control" id="date_from" name="date_from" value="{{ request('date_from') }}"></div>
          <div class="col-md-2"><label for="date_to">{{ translate('Date To') }}</label><input type="date" class="form-control" id="date_to" name="date_to" value="{{ request('date_to') }}"></div>
          <div class="col-md-2"><label for="status">{{ translate('Status') }}</label><select class="form-control aiz-selectpicker" id="status" name="status"><option value="">{{ translate('Unpaid + Partial Paid') }}</option><option value="all" {{ request('status') === 'all' ? 'selected' : '' }}>{{ translate('All Statuses') }}</option><option value="unpaid" {{ request('status') === 'unpaid' ? 'selected' : '' }}>{{ translate('Unpaid') }}</option><option value="partial_paid" {{ request('status') === 'partial_paid' ? 'selected' : '' }}>{{ translate('Partial Paid') }}</option><option value="paid" {{ request('status') === 'paid' ? 'selected' : '' }}>{{ translate('Paid') }}</option><option value="force_closed" {{ request('status') === 'force_closed' ? 'selected' : '' }}>{{ translate('Force Closed') }}</option></select></div>
          <div class="col-md-3"><button type="submit" class="btn btn-primary">{{ translate('Filter') }}</button> <a href="{{ route('admin.otherExpenseList') }}" class="btn btn-light">{{ translate('Reset') }}</a></div>
        </div>
      </form>

      <div class="table-responsive">
        <table class="table table-hover expense-list-table mb-0">
          <thead><tr><th><input type="checkbox" id="other-expense-select-all" aria-label="{{ translate('Select all expenses on this page') }}"></th><th>#</th><th>{{ translate('Date') }}</th><th>{{ translate('Type') }}</th><th>{{ translate('Expense Head') }}</th><th>{{ translate('Branch') }}</th><th>{{ translate('Vendor') }}</th>
                <th>{{ translate('Bank Account Number') }}</th>
                <th>{{ translate('IFSC Code') }}</th>
                <th>{{ translate('Reference') }}</th><th class="text-right">{{ translate('Total Amount') }}</th><th class="text-right">{{ translate('Paid Amount') }}</th><th class="text-right">{{ translate('Pending Amount') }}</th><th>{{ translate('Status') }}</th><th class="text-center">{{ translate('Action') }}</th></tr></thead>
          <tbody>
            @forelse($otherExpenses as $otherExpense)
              @php
                $paidAmount = max(0, (float) $otherExpense->paid_amount);
                $pendingAmount = max(0, (float) $otherExpense->pending_amount);
                $remainingPayableAmount = max(0, (float) $otherExpense->amount - $paidAmount);
                $storedStatus = strtolower((string) ($otherExpense->status ?? ''));
                if ($storedStatus === 'force_closed') { $statusLabel = translate('Force Closed'); $statusClass = 'badge-secondary'; }
                elseif ($pendingAmount <= 0) { $statusLabel = translate('Paid'); $statusClass = 'badge-success'; }
                elseif ($paidAmount > 0) { $statusLabel = translate('Partial Paid'); $statusClass = 'badge-warning'; }
                else { $statusLabel = translate('Unpaid'); $statusClass = 'badge-danger'; }
              @endphp
              <tr>
                <td><input type="checkbox" class="other-expense-export-select" value="{{ $otherExpense->id }}" data-branch-id="{{ $otherExpense->branch_id }}" data-name="{{ $otherExpense->vendor_name ?: ('#' . $otherExpense->id) }}" aria-label="{{ translate('Select other expense') }} #{{ $otherExpense->id }}"></td>
                <td>{{ $otherExpenses->firstItem() + $loop->index }}</td>
                <td>{{ optional($otherExpense->expense_date)->format('d-m-Y') }}</td>
                <td>{{ ucfirst((string) $otherExpense->expense_type) }}</td>
                <td>{{ $otherExpense->expense_head_text ?: ($otherExpense->expense_head_id ?: '-') }}</td>
                <td>{{ optional($otherExpense->branch)->name ?: ($otherExpense->branch_id ?: '-') }}</td>
                <td>
                    {{ $otherExpense->vendor_name ?: (optional($otherExpense->vendor)->name ?: '-') }}
                </td>
                
                <td>
                    {{ $otherExpense->bank_account_number ?: '-' }}
                </td>
                
                <td>
                    {{ $otherExpense->ifsc_code ?: '-' }}
                </td>
                <td>
                  {{ $otherExpense->bill_text ?: ($otherExpense->expense_text ?: ($otherExpense->bill_id ?: ($otherExpense->expense_id ?: '-'))) }}
                  @if($otherExpense->attachment_path)<br><a href="{{ $otherExpense->attachment_path }}" target="_blank" rel="noopener" class="small">{{ translate('View File') }}</a>@endif
                </td>
                <td class="text-right">{{ single_price((float) $otherExpense->amount) }}</td>
                <td class="text-right">
                  @if($storedStatus !== 'force_closed' && $remainingPayableAmount > 0)
                    <button type="button" class="btn btn-link p-0" onclick="var e=document.getElementById('paid-editor-{{ $otherExpense->id }}');e.style.setProperty('display','block','important');this.style.display='none';e.querySelector('input').focus();" title="{{ translate('Update Paid Amount') }}">{{ single_price($paidAmount) }}</button>
                    <form id="paid-editor-{{ $otherExpense->id }}" class="mt-2" action="{{ route('admin.otherExpenseList.updatePaidAmount', $otherExpense->id) }}" method="post" style="display:none;min-width:210px;">@csrf<div class="input-group input-group-sm"><input type="number" class="form-control" name="paid_amount" min="0.01" max="{{ number_format($remainingPayableAmount, 2, '.', '') }}" step="0.01" placeholder="{{ translate('Max') }} {{ number_format($remainingPayableAmount, 2, '.', '') }}" oninput="if(parseFloat(this.value)>parseFloat(this.max))this.value=this.max;" required><div class="input-group-append"><button type="submit" class="btn btn-primary">{{ translate('Update') }}</button></div></div></form>
                  @else {{ single_price($paidAmount) }} @endif
                </td>
                <td class="text-right">{{ single_price($pendingAmount) }}</td>
                <td><span class="badge badge-inline {{ $statusClass }}">{{ $statusLabel }}</span></td>
                <td class="text-center"><a href="javascript:void(0);" class="btn btn-icon btn-sm btn-circle btn-soft-success toggle-history-row" data-target="#other-history-{{ $otherExpense->id }}" title="{{ translate('Show Payment History') }}" style="background-color:#89f000;"><i class="las la-chevron-down"></i></a> @if($storedStatus !== 'force_closed')<form action="{{ route('admin.otherExpenseList.forceClose', $otherExpense->id) }}" method="post" class="d-inline-block" onsubmit="return confirm('{{ translate('Are you sure you want to force close this request?') }}');">@csrf<button type="submit" class="btn btn-icon btn-sm btn-circle btn-soft-danger" title="{{ translate('Force Close') }}" aria-label="{{ translate('Force Close') }}"><i class="las la-lock"></i></button></form>@endif</td>
              </tr>
              <tr id="other-history-{{ $otherExpense->id }}" class="collapse expense-history-row">
                <td colspan="15" class="p-0"><div class="bg-light border rounded p-3 m-2"><h6 class="mb-3">{{ translate('Payment History') }}</h6>@if($otherExpense->paidHistories->isNotEmpty())<table class="table table-sm table-bordered bg-white expense-history-table mb-0"><thead><tr><th>{{ translate('Date') }}</th><th class="text-right">{{ translate('Amount') }}</th></tr></thead><tbody>@foreach($otherExpense->paidHistories as $history)<tr><td>{{ optional($history->created_at)->format('d-m-Y') }}</td><td class="text-right">{{ single_price((float) $history->amount) }}</td></tr>@endforeach</tbody></table>@else<div class="text-muted">{{ translate('No payment history found.') }}</div>@endif</div></td></tr>
            @empty
                <tr>
                    <td colspan="15" class="text-center py-4">
                        {{ translate('No other expenses found.') }}
                    </td>
                </tr>
            @endforelse
          </tbody>
        </table>
      </div>
      <div class="aiz-pagination mt-3">{{ $otherExpenses->links() }}</div>
    </div>
  </div>
  <div class="modal fade" id="addOtherExpense" tabindex="-1" role="dialog" aria-labelledby="addOtherExpenseLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
      <div class="modal-content">
        <form action="{{ route('admin.otherExpenseList.submit') }}" method="post" enctype="multipart/form-data" id="otherExpenseForm">
          @csrf
          <input type="hidden" name="expense_type" id="other_expense_type" value="{{ old('expense_type', 'normal') }}">
          <div class="modal-header">
            <h5 class="modal-title" id="addOtherExpenseLabel">{{ translate('Add Other Expenses') }}</h5>
            <button type="button" class="close" data-dismiss="modal" aria-label="Close">
              <span aria-hidden="true">&times;</span>
            </button>
          </div>
          <div class="modal-body">
            @if($expenseOptionsError)<div class="alert alert-danger">{{ $expenseOptionsError }} <a href="{{ route('admin.otherExpenseList') }}">Reload lists</a></div>@endif
            <div class="form-group">
              <label for="other_expense_date">{{ translate('Date') }}</label>
              <input type="date" class="form-control" id="other_expense_date" name="expense_date" value="{{ old('expense_date', now()->format('Y-m-d')) }}" required>
            </div>
            <div class="form-group">
              <label for="other_expense_head">{{ translate('Expenses List') }}</label>
              <select name="expense_head_id" id="other_expense_head" class="form-control" required>
                <option value="">{{ translate('Select Expense') }}</option>
                @foreach($chartOfAccounts ?? [] as $coaKey => $coaValue)
                  <option value="{{ $coaValue['account_id'] }}" {{ (string) old('expense_head_id') === (string) $coaValue['account_id'] ? 'selected' : '' }}>{{ $coaValue['account_name'] ?? $coaValue }}</option>
                @endforeach
              </select>
              <input type="hidden" name="expense_head_text" id="other_expense_head_text">
              <input type="hidden" name="expense_text" id="other_expense_text">
            </div>
            <div class="form-group">
              <label for="other_bill_expense">{{ translate('Bill Expenses') }}</label>
              <input type="checkbox" id="other_bill_expense" {{ old('expense_type') === 'bill' ? 'checked' : '' }}>
            </div>
            <div id="other_normal_bank_fields">
              <div class="form-group">
                <label for="other_normal_bank_account_number">{{ translate('Bank Account Number') }}</label>
                <input type="text" class="form-control" id="other_normal_bank_account_number" name="bank_account_number" value="{{ old('bank_account_number') }}" maxlength="50">
              </div>
              <div class="form-group">
                <label for="other_normal_ifsc_code">{{ translate('IFSC Code') }}</label>
                <input type="text" class="form-control" id="other_normal_ifsc_code" name="ifsc_code" value="{{ old('ifsc_code') }}" maxlength="20">
              </div>
            </div>
            <div id="other_bill_expense_fields" style="display:none;">
              <div class="form-group">
                <label for="other_vendor_id">{{ translate('Select Vendor Name') }}</label>
                <select name="vendor_id" id="other_vendor_id" class="form-control">
                  <option value="">{{ translate('Select Vendor') }}</option>
                  @foreach($vendorList ?? [] as $otherVendor)
                    <option
                      value="{{ $otherVendor->id }}"
                      {{ (string) old('vendor_id') === (string) $otherVendor->id ? 'selected' : '' }}
                      data-vendor-name="{{ $otherVendor->contact_name ?? $otherVendor->name ?? '' }}"
                      data-gst-no="{{ $otherVendor->gst_no ?? $otherVendor->gstin ?? '' }}"
                      data-bank-account-number="{{ $otherVendor->bank_account_number ?? '' }}"
                      data-ifsc-code="{{ $otherVendor->ifsc_code ?? '' }}"
                    >{{ $otherVendor->contact_name ?? $otherVendor->name ?? '-' }}</option>
                  @endforeach
                </select>
              </div>
              <div class="form-group">
                <label for="other_vendor_name">{{ translate('Vendor Name') }}</label>
                <input type="text" class="form-control" id="other_vendor_name" name="vendor_name" value="{{ old('vendor_name') }}">
              </div>
              <div class="form-group">
                <label for="other_bill_bank_account_number">{{ translate('Bank Account Number') }}</label>
                <input type="text" class="form-control" id="other_bill_bank_account_number" name="bank_account_number" value="{{ old('bank_account_number') }}" maxlength="50">
              </div>
              <div class="form-group">
                <label for="other_bill_ifsc_code">{{ translate('IFSC Code') }}</label>
                <input type="text" class="form-control" id="other_bill_ifsc_code" name="ifsc_code" value="{{ old('ifsc_code') }}" maxlength="20">
              </div>
              <div class="form-group">
                <label for="other_gst_no">{{ translate('GST No') }}</label>
                <input type="text" class="form-control" id="other_gst_no" name="gst_no" value="{{ old('gst_no') }}">
                <span id="other_gst_loading" class="text-info" style="display:none;">Checking GST...</span>
                <span id="other_gst_success" class="text-success"></span>
                <span id="other_gst_error" class="text-danger"></span>
              </div>
              <div class="form-group">
                <label for="other_gst_tax">{{ translate('GST Tax') }}</label>
                <select name="gst_tax" id="other_gst_tax" class="form-control">
                  <option value="">{{ translate('Select GST Tax') }}</option>
                  @foreach($zohoTax ?? [] as $zTax)
                    <option value="{{ $zTax->tax_id }}" {{ (string) old('gst_tax') === (string) $zTax->tax_id ? 'selected' : '' }}>{{ $zTax->tax_name }} %</option>
                  @endforeach
                </select>
              </div>
              <div class="form-group">
                <label for="other_hsn_code">{{ translate('HSN Code') }}</label>
                <input type="text" class="form-control" id="other_hsn_code" name="hsn_code" value="{{ old('hsn_code') }}">
              </div>
              <div class="form-group">
                <label for="other_bill_number">{{ translate('Bill Number') }}</label>
              <input type="text" class="form-control" id="other_bill_number" name="bill_id" value="{{ old('bill_id') }}">
              <input type="hidden" name="bill_text" id="other_bill_text">
              </div>
            </div>
            <div class="form-group">
              <label for="other_branch_id">{{ translate('Warehouse') }}</label>
              <select name="branch_id" id="other_branch_id" class="form-control" required>
                <option value="">{{ translate('Select Warehouse') }}</option>
                @foreach($warehouse ?? [] as $otherWarehouse)
                  <option value="{{ $otherWarehouse->id }}" {{ old('branch_id', optional(auth()->user())->warehouse_id) == $otherWarehouse->id ? 'selected' : '' }}>{{ $otherWarehouse->name }}</option>
                @endforeach
              </select>
            </div>
            <div class="form-group">
              <label for="other_amount">{{ translate('Amount') }}</label>
              <input type="number" class="form-control" id="other_amount" name="amount" value="{{ old('amount') }}" min="0.01" step="0.01" required>
            </div>
            <div class="form-group">
              <label for="other_attachment">{{ translate('Upload Attachment') }}</label>
              <input type="file" class="form-control" id="other_attachment" name="attachment" accept=".jpg,.jpeg,.png,.pdf">
            </div>
            <div class="form-group mb-0">
              <label for="other_remarks">{{ translate('Description / Remarks') }}</label>
              <textarea class="form-control" id="other_remarks" name="remarks">{{ old('remarks') }}</textarea>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-dismiss="modal">{{ translate('Close') }}</button>
            <button type="submit" class="btn btn-primary" id="otherExpenseSubmitBtn" {{ $expenseOptionsError ? 'disabled' : '' }}>{{ translate('Submit') }}</button>
          </div>
        </form>
      </div>
    </div>
  </div>

@endsection

@section('script')
<script>
const selectedOtherExpenseIds = new Set();
let exportingOtherExpenses = false;

function updateOtherExpenseExportSelection() {
  const enabled = $('.other-expense-export-select:not(:disabled)');
  const checked = enabled.filter(':checked');
  $('#other-expense-select-all')
    .prop('checked', enabled.length > 0 && checked.length === enabled.length)
    .prop('indeterminate', checked.length > 0 && checked.length < enabled.length)
    .prop('disabled', enabled.length === 0 || exportingOtherExpenses);
  $('#otherExpenseExportCount').text(
    selectedOtherExpenseIds.size > 0
      ? selectedOtherExpenseIds.size + ' {{ translate('expenses selected') }}'
      : '{{ translate('All matching expenses will be exported') }}'
  );
}

$(document).on('change', '.other-expense-export-select', function () {
  this.checked ? selectedOtherExpenseIds.add(String(this.value)) : selectedOtherExpenseIds.delete(String(this.value));
  updateOtherExpenseExportSelection();
});

$('#other-expense-select-all').on('change', function () {
  const checked = this.checked;
  $('.other-expense-export-select:not(:disabled)').each(function () {
    $(this).prop('checked', checked).trigger('change');
  });
});

$('#otherExpenseExportForm').on('submit', async function (event) {
  event.preventDefault();
  if (exportingOtherExpenses) return;

  const form = this;
  const company = $('#otherExpenseExportCompany').val();
  const month = $('#otherExpenseExportMonth').val();
  const message = $('#otherExpenseExportMessage');
  const button = $('#otherExpenseExportButton');
  const companyBranches = {
    'Ace Tools Pvt Ltd': ['1', '2', '6'],
    'HATIMI EXIM': ['7'],
    'BMI EXIM': ['8']
  };

  if (!company || !month) {
    message.removeClass('text-success').addClass('text-danger').text('{{ translate('Select a company and expense month.') }}');
    return;
  }

  const allowedBranches = companyBranches[company] || [];
  const mismatches = [];
  $('.other-expense-export-select:checked').each(function () {
    if (!allowedBranches.includes(String($(this).attr('data-branch-id')))) {
      mismatches.push($(this).attr('data-name') || this.value);
    }
  });
  if (mismatches.length) {
    message.removeClass('text-success').addClass('text-danger')
      .text('{{ translate('These selected expenses do not belong to the chosen company:') }} ' + mismatches.join(', '));
    return;
  }

  const payload = new FormData(form);
  selectedOtherExpenseIds.forEach(function (id) { payload.append('other_expense_ids[]', id); });
  exportingOtherExpenses = true;
  button.prop('disabled', true);
  $('#otherExpenseExportCompany, #otherExpenseExportMonth, #other-expense-select-all').prop('disabled', true);
  $('.other-expense-export-select').prop('disabled', true);
  message.removeClass('text-danger text-success').text('{{ translate('Preparing other expense export...') }}');

  try {
    const response = await fetch(form.action, {
      method: 'POST', body: payload, headers: {'Accept': 'application/json'}, credentials: 'same-origin'
    });
    if (!response.ok) {
      const error = await response.json().catch(function () { return {}; });
      const messages = [];
      if (error.errors) {
        Object.keys(error.errors).forEach(function (field) {
          const items = Array.isArray(error.errors[field]) ? error.errors[field] : [error.errors[field]];
          items.forEach(function (item) { if (item) messages.push(item); });
        });
      }
      throw new Error(messages.join(' ') || error.message || '{{ translate('Unable to export other expenses.') }}');
    }
    if (!(response.headers.get('Content-Type') || '').includes('text/csv')) {
      throw new Error('{{ translate('Unexpected export response. Please refresh and try again.') }}');
    }

    const blob = await response.blob();
    const url = URL.createObjectURL(blob);
    const disposition = response.headers.get('Content-Disposition') || '';
    const match = disposition.match(/filename="?([^";]+)"?/i);
    const link = document.createElement('a');
    link.href = url;
    link.download = match ? match[1] : 'Other_Expense.csv';
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
    message.removeClass('text-danger').addClass('text-success').text('{{ translate('Other expense CSV downloaded successfully.') }}');
  } catch (error) {
    message.removeClass('text-success').addClass('text-danger')
      .text(error.message || '{{ translate('Unable to export other expenses.') }}');
  } finally {
    exportingOtherExpenses = false;
    button.prop('disabled', false);
    $('#otherExpenseExportCompany, #otherExpenseExportMonth').prop('disabled', false);
    $('.other-expense-export-select').prop('disabled', false);
    updateOtherExpenseExportSelection();
  }
});

updateOtherExpenseExportSelection();

document.addEventListener('DOMContentLoaded', function () {
  const form = document.getElementById('otherExpenseForm');
  const field = id => document.getElementById(id);
  const bill = field('other_bill_expense');
  const vendor = field('other_vendor_id');
  const gst = field('other_gst_no');
  const submit = field('otherExpenseSubmitBtn');
  const billFields = ['other_vendor_id', 'other_vendor_name', 'other_gst_no', 'other_gst_tax', 'other_hsn_code', 'other_bill_number'];
  let timer;
  let sequence = 0;
  function syncText() {
    const head = field('other_expense_head');
    field('other_expense_head_text').value = head.value ? head.options[head.selectedIndex].textContent.trim() : '';
    field('other_expense_text').value = field('other_remarks').value;
    field('other_bill_text').value = bill.checked ? field('other_bill_number').value : '';
  }
  function clearGstStatus() {
    clearTimeout(timer);
    sequence++;
    field('other_gst_loading').style.display = 'none';
    field('other_gst_success').textContent = '';
    field('other_gst_error').textContent = '';
  }
  function syncBill() {
    field('other_expense_type').value = bill.checked ? 'bill' : 'normal';
    field('other_bill_expense_fields').style.display = bill.checked ? 'block' : 'none';
    field('other_normal_bank_fields').style.display = bill.checked ? 'none' : 'block';
    field('other_normal_bank_account_number').disabled = bill.checked;
    field('other_normal_ifsc_code').disabled = bill.checked;
    field('other_bill_bank_account_number').disabled = !bill.checked;
    field('other_bill_ifsc_code').disabled = !bill.checked;
    billFields.forEach(id => {
      field(id).required = bill.checked;
      field(id).disabled = !bill.checked;
    });
    clearGstStatus();
    syncText();
  }
  bill.addEventListener('change', syncBill);
  vendor.addEventListener('change', function () {
    clearGstStatus();
    const option = vendor.options[vendor.selectedIndex];
    field('other_vendor_name').value = option?.dataset.vendorName || '';
    gst.value = option?.dataset.gstNo || '';
    field('other_bill_bank_account_number').value = option?.dataset.bankAccountNumber || '';
    field('other_bill_ifsc_code').value = option?.dataset.ifscCode || '';
  });
  field('other_expense_head').addEventListener('change', syncText);
  field('other_remarks').addEventListener('input', syncText);
  field('other_bill_number').addEventListener('input', syncText);
  gst.addEventListener('input', function () {
    clearGstStatus();
    gst.value = gst.value.trim().toUpperCase();
    if (gst.value.length !== 15) return;
    const current = sequence;
    const value = gst.value;
    timer = setTimeout(async function () {
      field('other_gst_loading').style.display = 'inline';
      try {
        const response = await fetch(@json(route('admin.otherExpenseList.verifyGst')), {
          method: 'POST', credentials: 'same-origin',
          headers: {'Accept': 'application/json', 'Content-Type': 'application/json',
            'X-CSRF-TOKEN': form.querySelector('[name="_token"]').value},
          body: JSON.stringify({gst_no: value})
        });
        const data = await response.json();
        if (current !== sequence) return;
        field(response.ok && data.success ? 'other_gst_success' : 'other_gst_error').textContent = data.message || 'Unable to verify GST';
      } catch (error) {
        if (current === sequence) field('other_gst_error').textContent = 'Unable to verify GST';
      } finally {
        if (current === sequence) field('other_gst_loading').style.display = 'none';
      }
    }, 500);
  });
  form.addEventListener('submit', function (event) {
    syncText();
    const attachment = field('other_attachment').files[0];
    if (attachment && attachment.size > 10 * 1024 * 1024) {
      event.preventDefault();
      field('other_attachment').setCustomValidity('Attachment must be 10 MB or smaller.');
      field('other_attachment').reportValidity();
      return;
    }
    submit.disabled = true;
    submit.textContent = 'Submitting...';
  });
  field('other_attachment').addEventListener('change', function () { this.setCustomValidity(''); });
  $('#addOtherExpense').on('hidden.bs.modal', function () { clearGstStatus(); });
  syncBill();
  @if(session('other_expense_error') || $errors->has('expense_date') || $errors->has('expense_type') || $errors->has('expense_head_id') || $errors->has('branch_id') || $errors->has('vendor_id') || $errors->has('vendor_name') || $errors->has('bank_account_number') || $errors->has('ifsc_code') || $errors->has('gst_no') || $errors->has('gst_tax') || $errors->has('hsn_code') || $errors->has('bill_id') || $errors->has('amount') || $errors->has('attachment') || $errors->has('remarks'))
    $('#addOtherExpense').modal('show');
  @endif
});

</script>
<script>$(document).on('click','.toggle-history-row',function(){const t=$($(this).data('target'));t.toggleClass('show');$(this).find('i').toggleClass('la-chevron-down la-chevron-up');});</script>
@endsection
