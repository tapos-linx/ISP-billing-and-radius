@extends('filament.layouts.app')

@section('content')
<div class="flex flex-col h-full">
    <div class="border-b border-gray-800 flex items-center justify-between">
        <h2 class="font-semibold text-lg">Ledger Accounts</h2>
        <div>
            {{ $headerActions->render() }}
        </div>
    </div>

    <div class="flex-1 overflow-x-auto">
        {{ $table->render() }}
    </div>
</div>
@endsection