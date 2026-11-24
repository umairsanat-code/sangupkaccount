@extends('layouts.master')

@section('title', 'Ticket Rebranding')

@section('style')
<style>
    /* The module runs in its own document (iframe) so its styles and the admin theme never clash. */
    .ticket-rebranding-frame {
        display: block;
        width: 100%;
        height: calc(100vh - 160px);
        min-height: 560px;
        border: 1px solid #e5e7eb;
        border-radius: 12px;
        background: #f3f5f8;
        box-shadow: 0 6px 20px rgba(16, 24, 40, 0.06);
    }
</style>
@endsection

@section('content')
<div class="content-wrapper">
    <div class="container-fluid py-3">
        <iframe
            src="{{ route('ticket_rebranding.file', 'index.html') }}"
            class="ticket-rebranding-frame"
            title="Ticket Rebranding"
        ></iframe>
    </div>
</div>
@endsection
