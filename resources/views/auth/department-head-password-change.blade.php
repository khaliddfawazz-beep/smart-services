<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>تغيير كلمة المرور</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-gray-100">
    <div class="min-h-screen flex items-center justify-center px-4">
        <div class="w-full max-w-md rounded-xl bg-white p-8 shadow-lg">
            <h1 class="mb-6 text-center text-2xl font-bold text-gray-900">تغيير كلمة المرور</h1>

            @if ($errors->any())
                <div class="mb-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700">
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route('filament.admin.password-change.store') }}">
                @csrf

                <div class="mb-4">
                    <label for="password" class="mb-2 block text-sm font-medium text-gray-700">كلمة المرور الجديدة</label>
                    <input id="password" name="password" type="password" required class="w-full rounded-md border border-gray-300 px-3 py-2 focus:border-indigo-500 focus:outline-none" autocomplete="new-password">
                </div>

                <div class="mb-6">
                    <label for="password_confirmation" class="mb-2 block text-sm font-medium text-gray-700">تأكيد كلمة المرور</label>
                    <input id="password_confirmation" name="password_confirmation" type="password" required class="w-full rounded-md border border-gray-300 px-3 py-2 focus:border-indigo-500 focus:outline-none" autocomplete="new-password">
                </div>

                <button type="submit" class="w-full rounded-md bg-indigo-600 px-4 py-2 font-semibold text-white hover:bg-indigo-500">
                    تحديث كلمة المرور
                </button>
            </form>
        </div>
    </div>
</body>
</html>
