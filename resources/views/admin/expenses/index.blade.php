@extends('layouts.master')
@section('title', 'Expenses')

@section('content')
    <div class="content-wrapper">
        <div class="container-fluid pt-3">

            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3" style="gap:.75rem;">
                <h1 class="h3 mb-0 font-weight-bold">Expenses</h1>
                <button class="btn btn-success shadow-sm" data-toggle="modal" data-target="#createExpenseModal">
                    <i class="fas fa-plus"></i> Add New Expense
                </button>
            </div>

            {{-- Success Message --}}
            @if (session('success'))
                <div class="alert alert-success shadow-sm">{{ session('success') }}</div>
            @endif

            {{-- Filter Section --}}
            <div class="card shadow-sm mb-4">
                <div class="card-body">
                    <div class="row align-items-end">
                        <div class="col-sm-6 col-lg-3 mb-2">
                            <label for="startDate">Start Date</label>
                            <input type="date" id="startDate" class="form-control">
                        </div>
                        <div class="col-sm-6 col-lg-3 mb-2">
                            <label for="endDate">End Date</label>
                            <input type="date" id="endDate" class="form-control">
                        </div>
                        <div class="col-sm-6 col-lg-2 mb-2">
                            <button id="filterBtn" class="btn btn-primary btn-block"><i class="fas fa-filter"></i> Filter</button>
                        </div>
                        <div class="col-sm-6 col-lg-4 mb-2 text-lg-right">
                            <span class="d-block"><strong>Total Records:</strong> <span id="totalCount" class="text-info fw-bold">0</span></span>
                            <span class="d-block"><strong>Total Amount:</strong> <span id="totalAmount" class="text-success fw-bold">0.00</span></span>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Table --}}
            <div class="card shadow-sm">
                <div class="card-body">

                    <!-- Export Buttons -->
                    <div class="mb-2 text-end">
                        <button id="csvBtn" class="btn btn-outline-success btn-sm me-2 shadow-sm">⬇️ CSV</button>
                        <button id="pdfBtn" class="btn btn-outline-danger btn-sm shadow-sm">📄 PDF</button>
                    </div>

                    <table id="expenseTable" class="table table-bordered table-striped table-hover w-100">
                        <thead class="table-dark text-center">
                        <tr>
                            <th>Date</th>
                            <th>Category</th>
                            <th>Amount (€)</th>
                            <th>Description</th>
                            <th class="no-export" style="width:120px;">Actions</th>
                        </tr>
                        </thead>
                    </table>

                </div>
            </div>

        </div>
    </div>

{{--    @include('expenses.modals')--}}
    <!-- ============================
     CREATE EXPENSE MODAL
============================= -->
    <div class="modal fade" id="createExpenseModal" tabindex="-1" aria-labelledby="createExpenseModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content shadow-lg border-0 rounded-4">

                <div class="modal-header bg-primary text-white rounded-top-4">
                    <h5 class="modal-title fw-bold">➕ Add New Expense</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>

                <form action="{{ route('expenses.store') }}" method="POST">
                    @csrf

                    <div class="modal-body p-4">

                        <div class="row g-3">

                            <div class="col-md-4">
                                <label class="form-label fw-bold">Date</label>
                                <input type="date" name="date" class="form-control rounded-3" required>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-bold">Category</label>
                                <input type="text" name="category" class="form-control rounded-3" required>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-bold">Amount</label>
                                <input type="number" step="0.01" name="amount" class="form-control rounded-3" required>
                            </div>

                            <div class="col-md-12">
                                <label class="form-label fw-bold">Description</label>
                                <textarea name="description" rows="3" class="form-control rounded-3"></textarea>
                            </div>

                        </div>

                    </div>

                    <div class="modal-footer border-top-0">
                        <button type="submit" class="btn btn-primary px-4 rounded-pill shadow-sm">
                            💾 Save Expense
                        </button>
                    </div>
                </form>

            </div>
        </div>
    </div>

    <!-- ============================
            EDIT EXPENSE MODAL
    ============================= -->
    <div class="modal fade" id="editExpenseModal" tabindex="-1" aria-labelledby="editExpenseModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content shadow-lg border-0 rounded-4">

                <div class="modal-header bg-warning text-dark rounded-top-4">
                    <h5 class="modal-title fw-bold">✏️ Edit Expense</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>

                <form id="editExpenseForm" method="POST">
                    @csrf
                    @method('PUT')

                    <div class="modal-body p-4">

                        <div class="row g-3">

                            <div class="col-md-4">
                                <label class="form-label fw-bold">Date</label>
                                <input type="date" id="edit-date" name="date" class="form-control rounded-3" required>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-bold">Category</label>
                                <input type="text" id="edit-category" name="category" class="form-control rounded-3" required>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-bold">Amount</label>
                                <input type="number" step="0.01" id="edit-amount" name="amount" class="form-control rounded-3" required>
                            </div>

                            <div class="col-md-12">
                                <label class="form-label fw-bold">Description</label>
                                <textarea id="edit-description" name="description" rows="3" class="form-control rounded-3"></textarea>
                            </div>

                        </div>

                    </div>

                    <div class="modal-footer border-top-0">
                        <button type="submit" class="btn btn-warning text-dark px-4 rounded-pill shadow-sm fw-bold">
                            ✔ Update Expense
                        </button>
                    </div>
                </form>

            </div>
        </div>
    </div>

@endsection

@section('script')
    <!-- DataTables + Buttons -->

    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.36/pdfmake.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.36/vfs_fonts.js"></script>

    <script>
        $(function () {

            var table = $('#expenseTable').DataTable({
                processing: true,
                serverSide: true,
                dom: DT_DOM,
                lengthMenu: [[5, 10, 25, 50, 100, -1], [5, 10, 25, 50, 100, "All"]],

                buttons: [
                    {
                        extend: 'csvHtml5',
                        title: 'Expense List',
                        className: 'd-none buttons-csv',
                        filename: 'Expense_List_Report',
                        exportOptions: {
                            modifier: { page: 'all' },
                            columns: ':not(.no-export)' // <-- Action column not exported
                        }
                    },
                    {
                        extend: 'pdfHtml5',
                        title: 'Expense Report',
                        className: 'd-none buttons-pdf',
                        filename: 'Expense_List_Report',
                        orientation: 'landscape',
                        pageSize: 'A4',
                        exportOptions: {
                            modifier: { page: 'all' },
                            columns: ':not(.no-export)' // <-- Remove Edit/Delete from PDF
                        }
                    }
                ],

                ajax: {
                    url: "{{ route('expenses.index') }}",
                    data: function (d) {
                        d.startDate = $('#startDate').val();
                        d.endDate = $('#endDate').val();
                    }
                },

                columns: [
                    { data: 'date', name: 'date' },
                    { data: 'category', name: 'category' },
                    { data: 'amount', name: 'amount' },
                    { data: 'description', name: 'description' },
                    { data: 'actions', name: 'actions', orderable: false, searchable: false, className: 'no-export' }
                ],

                drawCallback: function (settings) {
                    $('#totalAmount').text(settings.json.totalAmount);
                    $('#totalCount').text(settings.json.totalCount);
                }
            });

            $('#filterBtn').click(() => table.ajax.reload());

            $('#csvBtn').click(() => table.button('.buttons-csv').trigger());
            $('#pdfBtn').click(() => table.button('.buttons-pdf').trigger());
        });


        // Edit Modal Script
        $('#editExpenseModal').on('show.bs.modal', function (event) {
            const btn = $(event.relatedTarget);
            $('#editExpenseForm').attr('action', `/expenses/${btn.data('id')}`);
            $('#edit-date').val(btn.data('date'));
            $('#edit-category').val(btn.data('category'));
            $('#edit-amount').val(btn.data('amount'));
            $('#edit-description').val(btn.data('description'));
        });
    </script>

    <style>
        .table-hover tbody tr:hover {
            background-color: #eef7ff;
        }
        .btn {
            border-radius: 25px;
        }
        .dataTables_filter input {
            border-radius: 20px !important;
        }
    </style>

@endsection
