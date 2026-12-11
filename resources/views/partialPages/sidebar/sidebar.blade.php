<aside class="main-sidebar sidebar-dark-primary elevation-4">
    <!-- Brand Logo -->
    <a href="{{url('/')}}" class="brand-link">
        <i class="fas fa-plane mr-2" style="opacity:.85;"></i>
        <span class="brand-text">SanguTravel</span>
    </a>

    <!-- Sidebar -->
    <div class="sidebar">
        <!-- Sidebar user (optional) -->
    <div class="user-panel mt-3 pb-3 mb-3 d-flex">
        <div class="image">
          <img src="{{ asset('/img/default-avatar.svg') }}" class="img-circle elevation-2" alt="User Image">
        </div>
        <div class="info">
          <a href="#" class="d-block">{{ auth()->user()?auth()->user()->name:'Administrator' }}</a>
        </div>
      </div>


        <!-- Sidebar Menu -->
        <nav class="mt-2 main-left-sidebar">
            <ul class="nav nav-pills nav-sidebar flex-column" data-widget="treeview" role="menu" data-accordion="false">
                {{-- Role-based menu: each item needs its module permission (App\Support\Access, Roles & permissions page). --}}
                @can('module.dashboard')
                <li class="nav-item">
                    <a href="{{ url('home') }}" class="nav-link {{ request()->is('home') || request()->is('/') ? 'active-nav' : '' }}">
                        <i class="nav-icon fas fa-tachometer-alt"></i>
                        <p>Dashboard</p>
                    </a>
                </li>
                @endcan
                @can('module.members')
                <li class="nav-item">
                    <a href="{{ url('members') }}" class="nav-link {{ request()->is('members*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fas fa-users"></i>
                        <p>Members</p>
                    </a>
                </li>
                @endcan
                @if(\App\Support\Access::isSuperAdmin(auth()->user()))
                <li class="nav-item">
                    <a href="{{ route('roles.edit') }}" class="nav-link {{ request()->is('roles*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fas fa-user-shield"></i>
                        <p>Roles &amp; permissions</p>
                    </a>
                </li>
                @endif
                @can('module.queries')
                <li class="nav-item">
                    <a href="{{ url('inquiries') }}" class="nav-link {{ request()->is('inquiries*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fas fa-question-circle"></i>
                        <p>Query (Task)</p>
                    </a>
                </li>
                @endcan
                @can('module.customers')
                <li class="nav-item">
                    <a href="{{ url('teams') }}" class="nav-link {{ request()->is('teams*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fas fa-users"></i>
                        <p>Customer</p>
                    </a>
                </li>
                @endcan
                @can('module.tickets')
                <li class="nav-item">
                    <a href="{{ url('tickets') }}" class="nav-link {{ request()->is('tickets*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fas fa-users"></i>
                        <p>Tickets</p>
                    </a>
                </li>
                @endcan
                @can('module.pnr_tracker')
                <li class="nav-item">
                    <a href="{{ route('pnr.index') }}" class="nav-link {{ request()->is('pnr-tracker*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fas fa-plane-departure"></i>
                        <p>PNR Tracker
                            @if(($pnrAttention ?? 0) > 0)
                                <span class="right badge badge-danger" title="PNRs that need ticketing now">{{ $pnrAttention }}</span>
                            @endif
                        </p>
                    </a>
                </li>
                @endcan
                @can('module.cash_book')
                <li class="nav-item">
                    <a href="{{ route('daily_report.index') }}" class="nav-link {{ request()->is('daily_report*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fa fa-binoculars"></i>
                        <p>Daily Cash Book</p>
                    </a>
                </li>
                @endcan
                @can('module.ticket_rebranding')
                <li class="nav-item">
                    <a href="{{ route('ticket_rebranding.index') }}" class="nav-link {{ request()->is('ticket-rebranding*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fas fa-ticket-alt"></i>
                        <p>Ticket Rebranding</p>
                    </a>
                </li>
                @endcan
                @can('module.flight_finder')
                <li class="nav-item">
                    <a href="{{ route('flight_finder.create') }}" class="nav-link {{ request()->is('flight-finder*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fas fa-search-dollar"></i>
                        <p>Cheapest Flight Finder</p>
                    </a>
                </li>
                @endcan
                @can('module.visa_umrah')
                <li class="nav-item has-treeview {{ request()->is('visa-umrah*') ? 'menu-open' : '' }}">
                    <a href="#" class="nav-link {{ request()->is('visa-umrah*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fas fa-passport"></i>
                        <p>Visa &amp; Umrah <i class="right fa fa-angle-left"></i></p>
                    </a>
                    <ul class="nav nav-treeview">
                        <li class="nav-item">
                            <a href="{{ route('visa_umrah.dashboard') }}" class="nav-link {{ request()->is('visa-umrah') ? 'active' : '' }}">
                                <i class="fa fa-circle-o nav-icon"></i><p>Dashboard</p>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a href="{{ route('visa_umrah.agencies.index') }}" class="nav-link {{ request()->is('visa-umrah/agencies*') ? 'active' : '' }}">
                                <i class="fa fa-circle-o nav-icon"></i><p>Agencies / Suppliers</p>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a href="{{ route('visa_umrah.bookings.index', 'visa') }}" class="nav-link {{ request()->is('visa-umrah/visa/bookings*') ? 'active' : '' }}">
                                <i class="fa fa-circle-o nav-icon"></i><p>Visa Bookings</p>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a href="{{ route('visa_umrah.bookings.index', 'umrah') }}" class="nav-link {{ request()->is('visa-umrah/umrah/bookings*') ? 'active' : '' }}">
                                <i class="fa fa-circle-o nav-icon"></i><p>Umrah Bookings</p>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a href="{{ route('visa_umrah.reports') }}" class="nav-link {{ request()->is('visa-umrah/reports*') ? 'active' : '' }}">
                                <i class="fa fa-circle-o nav-icon"></i><p>Reports</p>
                            </a>
                        </li>
                    </ul>
                </li>
                @endcan
                @can('module.expenses')
                <li class="nav-item">
                    <a href="{{ url('expenses') }}" class="nav-link {{ request()->is('expenses*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fas fa-user-tag"></i>
                        <p>Expenses Management</p>
                    </a>
                </li>
                @endcan
                @can('module.card_payments')
                <li class="nav-item">
                    <a href="{{ url('card-payments') }}" class="nav-link {{ request()->is('card-payments*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fas fa-credit-card"></i>
                        <p>Card Payments</p>
                    </a>
                </li>
                @endcan
                @can('module.airlines')
                <li class="nav-item">
                    <a href="{{ url('airlines') }}" class="nav-link {{ request()->is('airlines*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fa fa-user"></i>
                        <p>Airlines</p>
                    </a>
                </li>
                @endcan
                @can('module.agents')
                <li class="nav-item">
                    <a href="{{ url('agents') }}" class="nav-link {{ request()->is('agents*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fa fa-binoculars"></i>
                        <p>Agents</p>
                    </a>
                </li>
                @endcan
                @can('module.vendors')
                <li class="nav-item">
                    <a href="{{ url('vendors') }}" class="nav-link {{ request()->is('vendors*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fa fa-binoculars"></i>
                        <p>Vendor</p>
                    </a>
                </li>
                @endcan
                @can('module.messages')
                <li class="nav-item">
                    <a href="{{ url('import_messsage') }}" class="nav-link {{ request()->is('import_messsage*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fa fa-envelope-open-text"></i>
                        <p>Messages</p>
                    </a>
                </li>
                @endcan
                @can('module.activity_log')
                <li class="nav-item">
                    <a href="{{ route('activity_log.index') }}" class="nav-link {{ request()->is('activity-log*') ? 'active-nav' : '' }}">
                        <i class="nav-icon fa fa-history"></i>
                        <p>Activity Log</p>
                    </a>
                </li>
                @endcan
            </ul>
        </nav>
        <!-- /.sidebar-menu -->
    </div>
    <!-- /.sidebar -->
</aside>
