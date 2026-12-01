<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <!-- CSRF Token -->
    <meta name="csrf-token" content="{{ csrf_token() }}">
     <link rel="icon" href="{{ asset('/img/logo/logo.svg') }}" type="image/svg+xml">

    <title>@hasSection('title')@yield('title') | @endif{{ config('app.name', 'Sangu') }}</title>
    <!-- Styles -->
    <link href="{{ asset('/css/app.css') }}" rel="stylesheet">
    <!--<link href="{{ asset('/css/custome.css') }}" rel="stylesheet">-->
    {{-- One DataTables look for every list page (Bootstrap 4, same as the rest of the app). Pages must not load their own copies. --}}
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap4.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap4.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap4.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/v4-shims.min.css" />

    <style>
        body,
        .content-wrapper,
        .card,
        .form-control,
        .btn,
        .table {
            font-family: 'Inter', sans-serif;
        }

        body {
            background: #f4f6fb;
            color: #1f2937;
        }

        .navbar-white {
            background: #ffffff !important;
            border-bottom: 1px solid #e5e7eb;
        }

        .main-sidebar {
            background: linear-gradient(180deg, #111827 0%, #1f2937 100%) !important;
        }

        .content-wrapper {
            background: transparent;
        }

        .card {
            border: 1px solid #e5e7eb;
            border-radius: 12px;
            box-shadow: 0 6px 20px rgba(16, 24, 40, 0.06);
        }

        .card-header {
            background: #ffffff;
            border-bottom: 1px solid #f1f5f9;
            border-top-left-radius: 12px !important;
            border-top-right-radius: 12px !important;
        }

        .btn {
            border-radius: 10px;
            font-weight: 600;
        }

        .btn-primary {
            background: #2563eb;
            border-color: #2563eb;
        }

        .btn-primary:hover {
            background: #1d4ed8;
            border-color: #1d4ed8;
        }

        .form-control,
        .custom-select {
            border-radius: 10px;
            border-color: #d1d5db;
            min-height: 40px;
        }

        .form-control:focus,
        .custom-select:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 0.2rem rgba(37, 99, 235, 0.15);
        }

        .table thead th {
            border-bottom: 1px solid #e5e7eb;
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            color: #64748b;
            background: #f8fafc;
        }

        .table td,
        .table th {
            vertical-align: middle;
        }

        .table-hover tbody tr:hover {
            background: #f8fbff;
        }

        .pagination .page-link {
            border-radius: 8px;
            margin: 0 2px;
        }

        .active-nav {
            background-color: rgba(59, 130, 246, 0.2) !important;
            color: #e2e8f0 !important;
            border-left: 3px solid #60a5fa;
        }

        /*.active-nav{*/
        /*    background-color: #19A2FF !important;*/
        /*    color:white !important;*/
        /*}*/
        /*.tooltip-primary~.tooltip>.tooltip-inner {*/
        /*  background-color: #19A2FF !important;*/
        /*  color:white;*/
        /*}*/
        /* .force-overflow
        {
            min-height: 450px;
        } */


        *::-webkit-scrollbar,
        *::-webkit-scrollbar-thumb {
            width: 26px;
            border-radius: 13px;
            background-clip: padding-box;
            border: 10px solid transparent;
            color: #9fb3c1 !important;
        }

        *::-webkit-scrollbar-thumb {
            box-shadow: inset 0 0 0 10px;
        }


        /* order inc aside */
        /*.order-aside-sidebar{*/
        /*    height:90vh;*/
        /*    overflow-y: scroll;*/
        /*}*/

        /* main left sidebar */
        /*.main-left-sidebar{*/
        /*    overflow-y: scroll;*/
        /*    max-height:78vh;*/
        /*}*/



        /* for datatable pagination responsiveness */
        @media(max-width: 575px) {
            /*div.dataTables_wrapper div.dataTables_paginate ul.pagination {*/
            /*    justify-content: center;*/
            /*    flex-wrap: wrap;*/
            /*}*/
        }
        /* Dark Mode Style */
        #notificationDropdownMenu {
            width: 350px;
            background-color: #222;
            color: #fff;
            max-height: 500px;
            overflow-y: auto;
            border-radius: 10px;
            padding: 20px;
            position: absolute;
            top: 100%;  /* right under the bell, aligned to its right edge */
            left: auto;
            right: 0;
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.5);
            z-index: 9999;
            display: none; /* Hide by default */
        }

        /* Header Section */
        .notification-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            padding-bottom: 10px;
            border-bottom: 2px solid #333;
        }

        .notification-header .dropdown-item.dropdown-header {
            font-size: 20px;
            font-weight: bold;
            color: #fff;
        }

        .notification-header #markAllAsRead {
            font-size: 14px;
            color: #1DB954;
            background: none;
            border: none;
            cursor: pointer;
            transition: color 0.3s;
        }

        .notification-header #markAllAsRead:hover {
            color: #1ED760;
        }

        /* Styling for Unread Messages */
        #notificationList .dropdown-item {
            padding: 15px;
            border-radius: 8px;
            background-color: #333;
            margin-bottom: 10px;
            cursor: pointer;
            display: flex;
            align-items: center;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.3);
            transition: all 0.3s ease-in-out;
        }

        #notificationList .dropdown-item:hover {
            background-color: #1ED760;
            transform: translateX(5px);
        }

        /* Ticket Number and Message Layout */
        #notificationList .dropdown-item strong {
            font-size: 16px;
            color: #fff;
        }
        /* Style for message text inside the box */
        #notificationList .dropdown-item p {
            font-size: 14px;
            color: #ccc;
            margin-top: 5px;
            white-space: pre-wrap; /* This ensures that long text will break into a new line */
            word-wrap: break-word; /* Allows long words to break and wrap within the container */
            overflow-wrap: break-word; /* Ensures words will break to fit within the container */
        }


        /* Unread Message Badge */
        #unreadCount {
            display: inline-block;
            background-color: #f44336;
            padding: 5px 10px;
            border-radius: 50%;
            color: white;
            font-size: 14px;
            position: absolute;
            top: -5px;
            right: -5px;
        }

        /* No Messages Placeholder */
        #noUnreadMessages {
            font-size: 14px;
            color: #ccc;
            text-align: center;
            padding: 20px;
        }

        /* Responsive Design */
        @media (max-width: 767px) {
            #notificationDropdownMenu {
                width: 300px;
            }

            #notificationList .dropdown-item {
                padding: 12px;
            }
        }

        /* No Extra Space when Clicking the Icon */
        #notificationDropdownMenu.show {
            display: block;
            top: 100%; /* Ensure the dropdown is aligned below the icon */
            opacity: 1;
        }

        #notificationDropdownMenu.hide {
            display: none;
        }

    </style>
    {{-- Spacing / alignment / font fixes for every page --}}
    <link href="{{ asset('/css/ui-fixes.css') }}?v={{ @filemtime(public_path('css/ui-fixes.css')) }}" rel="stylesheet">
    @yield('style')
</head>

<body class="hold-transition sidebar-mini">

<div class="wrapper" id="app">
    <!-- Header -->
@include('partialPages.header.header')
<!-- Sidebar -->
@include('partialPages.sidebar.sidebar')

@yield('content')
<!-- Footer -->
    @include('partialPages.footer.footer')
</div>

<script src="{{asset('/js/app.js')}}"></script>
{{-- DataTables 1.13 + Bootstrap 4 styling + export buttons + responsive, loaded once for every page --}}
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap4.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.bootstrap4.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.print.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap4.min.js"></script>
<script>
    // Same table toolbar on every list page: export buttons + page size left, search right, info + paging below.
    window.DT_DOM = "<'row align-items-center mb-2'<'col-md-7 dt-left'Bl><'col-md-5'f>>" +
                    "<'row'<'col-sm-12'tr>>" +
                    "<'row align-items-center mt-2'<'col-md-5'i><'col-md-7'p>>";

    (function ($) {
        // Some pages were written for Bootstrap 5 (data-bs-* attributes); the app runs Bootstrap 4.
        $(document).on('click', '[data-bs-toggle="modal"]', function (e) {
            e.preventDefault();
            var target = $(this).attr('data-bs-target') || $(this).attr('href');
            if (target) { $(target).modal('show'); }
        });
        $(document).on('click', '[data-bs-dismiss="modal"]', function () { $(this).closest('.modal').modal('hide'); });
        $(document).on('click', '[data-bs-toggle="collapse"]', function (e) {
            e.preventDefault();
            $($(this).attr('data-bs-target') || $(this).attr('href')).collapse('toggle');
        });
        $(document).on('click', '[data-bs-toggle="tab"], [data-bs-toggle="pill"]', function (e) { e.preventDefault(); $(this).tab('show'); });
        $(document).on('click', '[data-bs-toggle="dropdown"]', function (e) { e.preventDefault(); e.stopPropagation(); $(this).dropdown('toggle'); });

        // Wide tables scroll inside their card instead of running past its edge.
        $(document).on('init.dt', function (e, settings) {
            var $table = $(settings.nTable);
            if (!(settings.oScroll && settings.oScroll.sX) && !$table.parent().hasClass('dt-table-scroll') && !$table.closest('.table-responsive').length) {
                $table.wrap('<div class="dt-table-scroll"></div>');
            }
        });
    })(jQuery);
</script>
<script src="https://cdn.jsdelivr.net/npm/gasparesganga-jquery-loading-overlay@2.1.7/dist/loadingoverlay.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/popper.js/1.12.9/umd/popper.min.js"></script>
<script src="https://maps.googleapis.com/maps/api/js?key={{ env('GOOGLE_MAP_API') }}&libraries"></script>

<script>
    @if(count($errors) > 0)
        @foreach($errors->all() as $error)
            toastr.error("{{ $error }}");
        @endforeach
    @endif
    $(function () {
      $('[data-toggle="tooltip"]').tooltip()
    })
    var baseUrl="{{ url('/') }}"



</script>

@toastr_render

@yield('script')
{{-- unread Messages in the header bell: only for roles with the Messages module --}}
@can('module.messages')
<script>
    $(document).ready(function () {
        fetchUnreadMessages(); // Fetch messages when page loads

        function fetchUnreadMessages() {
            $.ajax({
                url: "{{ route('unread.messages') }}", // Your route to get unread messages
                type: "GET",
                success: function (response) {
                    let unreadCount = response.length;
                    let notificationList = $("#notificationList");
                    notificationList.empty();
                    $("#noUnreadMessages").hide(); // Hide 'No unread messages' placeholder

                    if (unreadCount > 0) {
                        $("#unreadCount").text(unreadCount).show();
                        response.forEach(function (message) {
                            notificationList.append(`
                    <a href="#" class="dropdown-item mark-as-read" data-id="${message.id}">
                        <div class="media">
                            <div class="media-body">
                                <strong>Message</strong>
                                <p>${message.message}</p> <!-- The message will now wrap with long text -->
                            </div>
                        </div>
                    </a>
                `);
                        });
                    } else {
                        $("#unreadCount").hide();
                        $("#noUnreadMessages").show(); // Show placeholder when no messages
                    }
                }
            });
        }

        // Mark message as read when clicked
        $(document).on("click", ".mark-as-read", function () {
            let messageId = $(this).data("id");
            $.ajax({
                url: "{{ route('mark.as.read') }}",
                type: "POST",
                data: { id: messageId, _token: "{{ csrf_token() }}" },
                success: function () {
                    fetchUnreadMessages(); // Refresh notifications
                }
            });
        });

        // Mark all messages as read
        $("#markAllAsRead").click(function () {
            $.ajax({
                url: "{{ route('mark.all.read') }}",
                type: "POST",
                data: { _token: "{{ csrf_token() }}" },
                success: function () {
                    fetchUnreadMessages(); // Refresh notifications
                }
            });
        });

        // Auto-refresh notifications every 30 seconds
        setInterval(fetchUnreadMessages, 30000);
    });

</script>
@endcan

</body>
</html>
