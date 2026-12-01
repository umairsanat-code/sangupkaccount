<nav class="main-header navbar navbar-expand navbar-white navbar-light">
    <!-- Left navbar links -->
    <ul class="navbar-nav">
        <li class="nav-item">
            <a class="nav-link text-black" data-widget="pushmenu" href="#"><i class="fa fa-bars"></i></a>
        </li>
    </ul>

    <!-- Right navbar links -->
    <ul class="navbar-nav ml-auto">

        @if(($pnrAttention ?? 0) > 0)
            {{-- PNR Tracker: PNRs that need ticketing now --}}
            <li class="nav-item">
                <a class="nav-link" href="{{ route('pnr.index') }}" title="{{ $pnrAttention }} PNR(s) need ticketing now">
                    <i class="fa fa-clock" style="color:#dc2626;"></i>
                    <span class="badge badge-danger">{{ $pnrAttention }}</span>
                </a>
            </li>
        @endif

        @can('module.messages')
        <li class="nav-item dropdown">
            <a class="nav-link" href="#" id="notificationDropdown" data-toggle="dropdown">
                <i class="fa fa-bell"></i>
                <span class="badge badge-danger" id="unreadCount" style="display: none;">0</span>
            </a>
            <div class="dropdown-menu dropdown-menu-right" id="notificationDropdownMenu">
                <div class="notification-header">
                    <span class="dropdown-item dropdown-header">Unread Messages</span>
                    <button id="markAllAsRead" class="btn btn-link">Mark All as Read</button>
                </div>
                <div id="notificationList">
                    <div class="text-center p-2" id="noUnreadMessages" style="display: none;">No unread messages</div>
                </div>
            </div>
        </li>
        @endcan


        <!-- User Profile Dropdown -->
        <li class="nav-item dropdown">
            <a class="nav-link dropdown-toggle" href="#" id="userDropdown" data-toggle="dropdown">
                <img src="{{ asset('/img/default-avatar.svg') }}" alt="Avatar" class="rounded-circle user-avatar"
                     onerror="this.onerror=null;this.src='{{ asset('/img/default-avatar.svg') }}';">
            </a>
            <div class="dropdown-menu dropdown-menu-right">
                <span class="dropdown-item">{{ auth()->user()->email }}</span>
                <div class="dropdown-divider"></div>
                <a class="dropdown-item" href="{{ url('/reset-pwd') }}">Change my password</a>
                <form action="{{ route('logout') }}" method="post">
                    @csrf
                    <button class="dropdown-item text-danger">Logout</button>
                </form>
            </div>
        </li>
    </ul>
</nav>
