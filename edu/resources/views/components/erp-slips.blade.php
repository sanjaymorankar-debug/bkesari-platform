@props(['slips'])
{{-- One-time passwords, on screen once and stored nowhere. --}}
@if ($slips !== [])
    <div role="status" class="bg-white rounded-lg shadow p-6 overflow-x-auto">
        <h3 class="font-semibold text-gray-900 mb-1">Sign-ins to hand over now</h3>
        <p class="text-sm text-gray-600 mb-4">These passwords are shown once. Print this page or write them down. Students sign in at bkesari.com with the user name and password here, then choose their own password.</p>
        <table class="w-full text-sm text-left">
            <thead class="text-gray-600 border-b"><tr>@foreach (['Student', 'User name', 'Password'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
            <tbody>@foreach ($slips as $slip) <tr class="border-b last:border-0"><th scope="row" class="py-2 pr-4 font-normal">{{ $slip['name'] }}</th><td class="py-2 pr-4 font-mono">{{ $slip['login'] }}</td><td class="py-2 pr-4 font-mono">{{ $slip['password'] }}</td></tr> @endforeach</tbody>
        </table>
    </div>
@endif
