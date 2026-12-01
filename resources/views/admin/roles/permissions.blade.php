@extends('layouts.master')

@section('title', 'Roles & permissions')

@section('style')
<style>
    .perm-table th, .perm-table td { vertical-align: middle; }
    .perm-table thead th { white-space: nowrap; text-align: center; }
    .perm-table thead th:first-child { text-align: left; }
    .perm-table td.check { text-align: center; width: 150px; }
    .perm-table input[type=checkbox] { width: 18px; height: 18px; cursor: pointer; }
    .perm-group td { background: #f3f4f6; font-weight: 700; font-size: 12.5px; text-transform: uppercase; letter-spacing: .4px; color: #4b5563; }
    .perm-role { font-weight: 700; }
    .perm-count { display: block; font-weight: 400; font-size: 12px; color: #6b7280; }
    .perm-all { font-size: 12px; font-weight: 600; }
    .perm-super { color: #7c3aed; font-size: 18px; }
</style>
@endsection

@section('content')
<div class="content-wrapper">
    <div class="container-fluid pt-3 pb-4" style="max-width: 1000px;">
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3" style="gap: 10px;">
            <div>
                <h4 class="mb-0 font-weight-bold">🛡️ Roles &amp; permissions</h4>
                <div class="text-muted small">Tick what each role can open and do. The Super Admin always has everything. Only a Super Admin sees this page.</div>
            </div>
            <a href="{{ route('members.index') }}" class="btn btn-outline-secondary"><i class="fas fa-users"></i> Members</a>
        </div>

        <div class="alert alert-info py-2">
            <i class="fas fa-lock"></i> <b>Bookings are a fixed rule:</b> Staff see only the PNRs and Daily Cash Book entries they added
            themselves; Admin and Super Admin see everyone's. It doesn't depend on the tick boxes below.
        </div>

        <form method="POST" action="{{ route('roles.update') }}">
            @csrf
            <div class="card">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-bordered mb-0 perm-table">
                            <thead>
                                <tr>
                                    <th>Module / right</th>
                                    @foreach($roleLabels as $role => $label)
                                        <th>
                                            <span class="perm-role">{{ $label }}</span>
                                            <span class="perm-count">{{ $counts[$role] }} {{ $counts[$role] === 1 ? 'member' : 'members' }}</span>
                                            @if(in_array($role, $editable, true))
                                                <a href="#" class="perm-all" data-role="{{ $role }}">tick all / none</a>
                                            @endif
                                        </th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach(['Modules (menu items)' => $modules, 'Extra rights' => $extras] as $group => $permissions)
                                    <tr class="perm-group"><td colspan="{{ count($roleLabels) + 1 }}">{{ $group }}</td></tr>
                                    @foreach($permissions as $permission => $label)
                                        <tr>
                                            <td>{{ $label }}</td>
                                            @foreach($roleLabels as $role => $roleLabel)
                                                <td class="check">
                                                    @if(in_array($role, $editable, true))
                                                        <input type="checkbox" name="permissions[{{ $role }}][]" value="{{ $permission }}" data-role="{{ $role }}"
                                                               aria-label="{{ $roleLabel }}: {{ $label }}"
                                                               {{ in_array($permission, $granted[$role], true) ? 'checked' : '' }}>
                                                    @else
                                                        <span class="perm-super" title="The Super Admin always has everything">✔</span>
                                                    @endif
                                                </td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="card-footer d-flex flex-wrap justify-content-between align-items-center" style="gap: 10px;">
                    <span class="text-muted small">
                        Changes apply on each member's next page. Admins can never change or delete a Super Admin, whatever is ticked here.
                    </span>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save</button>
                </div>
            </div>
        </form>
    </div>
</div>
@endsection

@section('script')
<script>
    $(function () {
        // "tick all / none" for one role
        $('.perm-all').on('click', function (e) {
            e.preventDefault();
            var $boxes = $('input[type=checkbox][data-role="' + $(this).data('role') + '"]');
            $boxes.prop('checked', $boxes.filter(':checked').length !== $boxes.length);
        });
    });
</script>
@endsection
