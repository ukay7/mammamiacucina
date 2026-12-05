@php($doc=app(\App\Services\DocumentTheme::class)->order($order, asConfirmation: $asConfirmation ?? false))
@include('documents.financial')
