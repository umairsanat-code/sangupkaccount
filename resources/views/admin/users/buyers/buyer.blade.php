@extends('layouts.master')
@section('title', 'Members')
@section('style')
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11.6.0/dist/sweetalert2.min.css">
<style>
    .user-card-header {
        background: linear-gradient(135deg, #eff6ff, #dbeafe);
        background-size: cover;
        background-position: center;
        position: relative;
        padding: 35px 15px;
    }

    /* Burgundy transparent overlay */
    .user-card-header::after {
        content: "";
        position: absolute;
        top: 0; left: 0; right: 0; bottom: 0;
        background: rgba(94, 55, 53, 0.85);
    }

    /* Ensure text stays above overlay */
    .user-card-header * {
        position: relative;
        z-index: 2;
    }

    /* Avatar style */
    .user-avatar {
        width: 80px;
        height: 80px;
        border: 3px solid #fff;
        transition: .3s;
    }

    .user-avatar:hover {
        transform: scale(1.08);
        box-shadow: 0 4px 15px rgba(94,55,53,0.6);
    }

    .description-header {
        font-size: 18px;
    }

    .description-text {
        font-size: 12px;
        letter-spacing: .5px;
    }

    .btn {
        border-radius: 10px;
    }

    /* role badges on the member cards */
    .role-pill { display:inline-block; padding:2px 10px; border-radius:999px; background:rgba(255,255,255,.22); font-size:12.5px; font-weight:700; font-style:normal; margin:0 2px; }
    .member-actions { gap:6px; }
    .member-locked { color:#6b7280; font-size:12.5px; text-align:center; }
</style>

@endsection

@section('content')
    <!-- Content Wrapper. Contains page content -->
    <div class="content-wrapper">
        <section class="content-header">
            <div class="container-fluid">
                <div class="mb-2 d-flex flex-wrap justify-content-between align-items-center" style="gap:10px;">
                    <div>
                        <h1 class="mb-0">Members</h1>
                        <div class="text-muted small">Every member has one role: Super Admin, Admin or Staff. A role decides which modules they can open.</div>
                    </div>
                    <div class="d-flex" style="gap:8px;">
                        @if($isSuper)
                            <a href="{{ route('roles.edit') }}" class="btn btn-outline-secondary"><i class="fas fa-user-shield"></i> Roles &amp; permissions</a>
                        @endif
                        <button class="btn btn-primary" data-toggle="modal" data-target="#addMemberModal"><i class="fas fa-user-plus"></i> Add New Member</button>
                    </div>
                </div>
            </div>
        </section>

        <section class="content">
            <div class="container-fluid">
                <div class="row">
                    @foreach ($users as $user)
                        @php
                            $role = $user->role_name;
                            $isSelf = $user->is($actor);
                            $banned = $user->status !== 'Active';
                            // an Admin can't touch a Super Admin
                            $locked = $role === \App\Support\Access::SUPER_ADMIN && !$isSuper;
                            $colors = [\App\Support\Access::SUPER_ADMIN => '#7c3aed', \App\Support\Access::ADMIN => '#2563eb', \App\Support\Access::STAFF => '#28a745'];
                        @endphp
                        <div class="col-md-4 mb-4">
                            <div class="card card-widget widget-user shadow-lg border-0 rounded-xl">
                                <div class="widget-user-header text-white text-center" style="background-color: {{ $banned ? '#6b7280' : ($colors[$role] ?? '#6b7280') }} !important">
                                    <h3 class="widget-user-username font-weight-bold mb-1" style="font-size:20px;">{{ $user->name }}</h3>
                                    <h5 class="widget-user-desc text-light" style="font-size:14px;">
                                        <span class="role-pill">{{ $roleLabels[$role] ?? 'No role' }}</span>
                                        @if($banned)<span class="role-pill">Banned</span>@endif
                                        @if($isSelf)<span class="role-pill">You</span>@endif
                                    </h5>
                                </div>

                                <div class="widget-user-image text-center mt-2">
                                    <img class="img-circle elevation-3 user-avatar" src="{{ asset('/img/default-avatar.svg') }}" alt="User Avatar">
                                </div>

                                <div class="card-footer">
                                    <div class="row text-center">
                                        <div class="col-sm-4 border-right">
                                            <div class="description-block">
                                                <h5 class="description-header font-weight-bold">{{ $user->total_sales }}</h5>
                                                <span class="description-text text-muted">SALES</span>
                                            </div>
                                        </div>
                                        <div class="col-sm-4 border-right">
                                            <div class="description-block">
                                                <h5 class="description-header font-weight-bold">{{ $user->total_profit }}</h5>
                                                <span class="description-text text-muted">EARNING</span>
                                            </div>
                                        </div>
                                        <div class="col-sm-4">
                                            <div class="description-block">
                                                <h5 class="description-header font-weight-bold">{{ $user->total_tickets }}</h5>
                                                <span class="description-text text-muted">TICKETS</span>
                                            </div>
                                        </div>
                                    </div>

                                    <hr>

                                    @if($locked)
                                        <div class="member-locked mb-2"><i class="fas fa-lock"></i> Only a Super Admin can change this member.</div>
                                    @endif
                                    <div class="d-flex flex-wrap justify-content-between member-actions">
                                        @unless($locked)
                                            <button class="btn btn-sm btn-outline-secondary editUserBtn"
                                                    data-id="{{ $user->id }}"
                                                    data-first_name="{{ $user->firstName }}"
                                                    data-last_name="{{ $user->lastName }}"
                                                    data-email="{{ $user->email }}"
                                                    data-role="{{ $role }}"
                                                    data-self="{{ $isSelf ? 1 : 0 }}"
                                                    data-toggle="modal" data-target="#editUserModal">
                                                <i class="fas fa-edit"></i> Edit
                                            </button>
                                            @unless($isSelf)
                                                <button class="btn btn-sm status-toggle-btn {{ $banned ? 'btn-outline-success' : 'btn-outline-danger' }}"
                                                        data-url="{{ route('members.toggleStatus', $user->id) }}"
                                                        data-name="{{ $user->name }}"
                                                        data-banning="{{ $banned ? 0 : 1 }}">
                                                    <i class="fas {{ $banned ? 'fa-user-check' : 'fa-user-slash' }}"></i> {{ $banned ? 'Activate' : 'Ban' }}
                                                </button>
                                                <button class="btn btn-sm btn-outline-danger deleteUserBtn"
                                                        data-url="{{ route('members.destroy', $user->id) }}"
                                                        data-name="{{ $user->name }}">
                                                    <i class="fas fa-trash"></i> Delete
                                                </button>
                                            @endunless
                                        @endunless
                                        <a href="{{ route('user.pending.tickets', $user->id) }}" class="btn btn-sm btn-outline-warning">Pending</a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- ===== Add member ===== --}}
        <div class="modal fade" id="addMemberModal" tabindex="-1" role="dialog" aria-labelledby="addMemberModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-lg" role="document">
                <form id="memberForm" method="POST" action="{{ route('members.store') }}" class="modal-content" autocomplete="off">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title">Add New Member</h5>
                        <button type="button" class="close" data-dismiss="modal">&times;</button>
                    </div>
                    <div class="modal-body row">
                        <div class="col-sm-6 form-group">
                            <label>First Name</label>
                            <input type="text" name="first_name" class="form-control" required>
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>Last Name</label>
                            <input type="text" name="last_name" class="form-control" required>
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>Email</label>
                            <input type="email" name="email" class="form-control" required>
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>Role</label>
                            <select name="role" class="form-control" required>
                                @foreach($assignable as $option)
                                    <option value="{{ $option }}" {{ $option === \App\Support\Access::STAFF ? 'selected' : '' }}>{{ $roleLabels[$option] }}</option>
                                @endforeach
                            </select>
                            <small class="text-muted d-block mt-1">Staff: limited modules · Admin: everything except Super Admin accounts · Super Admin: everything</small>
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>Password</label>
                            <input type="password" name="password" class="form-control" minlength="6" autocomplete="new-password" required>
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>Confirm Password</label>
                            <input type="password" name="password_confirmation" class="form-control" minlength="6" autocomplete="new-password" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="submit" class="btn btn-success">Save Member</button>
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- ===== Edit member ===== --}}
        <div class="modal fade" id="editUserModal" tabindex="-1" role="dialog" aria-labelledby="editUserModalLabel" aria-hidden="true">
            <div class="modal-dialog" role="document">
                <form method="POST" id="editMemberForm" autocomplete="off">
                    @csrf
                    @method('PUT')
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title">Edit Member</h5>
                            <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span>&times;</span></button>
                        </div>
                        <div class="modal-body">
                            <input type="hidden" name="user_id" id="edit-user-id">
                            <div class="form-group">
                                <label>First Name</label>
                                <input type="text" name="firstName" id="edit-first-name" class="form-control" required>
                            </div>
                            <div class="form-group">
                                <label>Last Name</label>
                                <input type="text" name="lastName" id="edit-last-name" class="form-control" required>
                            </div>
                            <div class="form-group">
                                <label>Email</label>
                                <input type="email" name="email" id="edit-email" class="form-control" required>
                            </div>
                            <div class="form-group">
                                <label>Role</label>
                                <select name="role" id="edit-role" class="form-control">
                                    @foreach($assignable as $option)
                                        <option value="{{ $option }}">{{ $roleLabels[$option] }}</option>
                                    @endforeach
                                </select>
                                <div class="text-muted small mt-1" id="edit-role-note" style="display:none;">You can’t change your own role.</div>
                                <small class="text-muted d-block mt-1">Staff: limited modules · Admin: everything except Super Admin accounts · Super Admin: everything</small>
                            </div>
                            <div class="form-group">
                                <label>New password <small class="text-muted">(leave empty to keep it)</small></label>
                                <input type="password" name="password" class="form-control" minlength="6" autocomplete="new-password">
                            </div>
                            <div class="form-group">
                                <label>Confirm new password</label>
                                <input type="password" name="password_confirmation" class="form-control" minlength="6" autocomplete="new-password">
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="submit" class="btn btn-primary">Update</button>
                            <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
        <!-- Pending Tickets Modal -->
        <!-- Pending Tickets Modal -->
                <div class="modal fade" id="pendingTicketModal" tabindex="-1" role="dialog" aria-labelledby="pendingTicketModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
                <div class="modal-content shadow-lg rounded-lg">
                    <div class="modal-header bg-warning text-white">
                        <h5 class="modal-title font-weight-bold">Pending Tickets Summary</h5>
                        <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                            <span>&times;</span>
                        </button>
                    </div>
                    <div class="modal-body">

                        <!-- Total Pending -->
                        <div class="mb-3 text-right">
                            <h5>Total Pending Amount: <span id="totalPendingAmount" class="text-danger font-weight-bold">0</span> €</h5>
                        </div>

                        <!-- Tickets Table -->
                        <div class="table-responsive">
                            <table id="pendingTicketsTable" class="table table-hover table-striped table-bordered">
                                <thead class="thead-dark">
  <tr>
            <th>#</th>
            <th>Ticket Number</th>
            <th>Purchase Price</th>
            <th>Sale Price</th>
            <th>Profit</th>
            <th>Pending Amount</th>
        </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>

                    </div>
                </div>
            </div>
        </div>

    </div>{{-- /.content-wrapper --}}
@endsection

@section('script')
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11.6.0/dist/sweetalert2.min.js"></script>
    <script>
        $(document).ready(function () {
            const CSRF = '{{ csrf_token() }}';
            // error text from a failed request (validation errors, or the reason the action was refused)
            function errorText(xhr) {
                const json = xhr.responseJSON || {};
                if (json.errors) return Object.values(json.errors).flat().join('\n');
                return json.message || 'Something went wrong. Please try again.';
            }

            // Initialize DataTable safely
            const table = $('#pendingTicketsTable').DataTable({
                destroy: true, // ensures reinitialization doesn't break
                processing: true,
                responsive: true,
                autoWidth: false
            });

            // Edit: fill the pop-up (your own role can't be changed)
            $('.editUserBtn').click(function () {
                const b = $(this), self = String(b.data('self')) === '1';
                const form = $('#editMemberForm');
                form[0].reset();
                $('#edit-user-id').val(b.data('id'));
                $('#edit-first-name').val(b.data('first_name'));
                $('#edit-last-name').val(b.data('last_name'));
                $('#edit-email').val(b.data('email'));
                $('#edit-role').val(b.data('role')).prop('disabled', self);
                $('#edit-role-note').toggle(self);
                form.attr('action', `/members/${b.data('id')}`);
            });

            // Ban / activate
            $('.status-toggle-btn').click(function () {
                const b = $(this), banning = String(b.data('banning')) === '1';
                Swal.fire({
                    title: (banning ? 'Ban ' : 'Activate ') + b.data('name') + '?',
                    text: banning ? 'They are signed out and can’t sign in until you activate them again.' : 'They can sign in again.',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: banning ? '#d33' : '#3085d6',
                    confirmButtonText: banning ? 'Yes, ban' : 'Yes, activate'
                }).then((result) => {
                    if (!result.isConfirmed) return;
                    $.post(b.data('url'), {_token: CSRF})
                        .done(function () { location.reload(); })
                        .fail(function (xhr) { Swal.fire('Not changed', errorText(xhr), 'error'); });
                });
            });

            // Delete (refused for members who have bookings or records: ban them instead)
            $('.deleteUserBtn').click(function () {
                const b = $(this);
                Swal.fire({
                    title: 'Delete ' + b.data('name') + '?',
                    text: 'This can’t be undone. Members with bookings or records can’t be deleted — ban them instead.',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#d33',
                    confirmButtonText: 'Yes, delete'
                }).then((result) => {
                    if (!result.isConfirmed) return;
                    $.ajax({url: b.data('url'), method: 'POST', data: {_token: CSRF, _method: 'DELETE'}})
                        .done(function (r) { Swal.fire('Deleted', r.message, 'success').then(function () { location.reload(); }); })
                        .fail(function (xhr) { Swal.fire('Not deleted', errorText(xhr), 'error'); });
                });
            });

            // Pending Tickets Modal
            $('.pendingTicketBtn').click(function () {
                const userId = $(this).data('id');
                const modal = $('#pendingTicketModal');
                const tbody = $('#pendingTicketsTable tbody');
                let totalPending = 0;

                $.ajax({
                    url: `/members/${userId}/pending-tickets`,
                    type: 'GET',
                    success: function (data) {
                        tbody.empty();
                        table.clear().draw(); // Clear existing DataTable

                        if (data.tickets.length) {
                            data.tickets.forEach((ticket, index) => {
                                const pendingAmount = parseFloat(ticket.sale_price) - parseFloat(ticket.purchase_price);
                                totalPending += pendingAmount;

                                const row = [
                                    index + 1,
                                    ticket.ticket_number,
                                    ticket.purchase_price + " €",
                                    ticket.sale_price + " €",
                                    ticket.profit + " €",
                                    pendingAmount.toFixed(2) + " €"
                                ];

                                table.row.add(row).draw(false); // Use row.add() to safely handle the data
                            });
                        } else {
                            tbody.append(`<tr><td colspan="6" class="text-center">No Pending Tickets</td></tr>`);
                        }

                        $('#totalPendingAmount').text(totalPending.toFixed(2));
                        modal.modal('show');
                    },
                    error: function () {
                        Swal.fire('Error', 'Could not fetch ticket data.', 'error');
                    }
                });
            });

            // Add member
            $('#memberForm').on('submit', function (e) {
                e.preventDefault();
                const form = $(this);
                if (form.find('input[name="password"]').val() !== form.find('input[name="password_confirmation"]').val()) {
                    Swal.fire({icon: 'error', title: 'Oops...', text: 'Passwords do not match!'});
                    return;
                }
                $.post(form.attr('action'), form.serialize())
                    .done(function (r) {
                        $('#addMemberModal').modal('hide');
                        Swal.fire('Member added', r.message, 'success').then(function () { location.reload(); });
                    })
                    .fail(function (xhr) { Swal.fire('Not added', errorText(xhr), 'error'); });
            });

            // Edit member
            $('#editMemberForm').on('submit', function (e) {
                e.preventDefault();
                const form = $(this);
                $.ajax({url: form.attr('action'), method: 'POST', data: form.serialize()})
                    .done(function (r) {
                        $('#editUserModal').modal('hide');
                        Swal.fire('Saved', r.message, 'success').then(function () { location.reload(); });
                    })
                    .fail(function (xhr) { Swal.fire('Not saved', errorText(xhr), 'error'); });
            });
        });
    </script>
@endsection
