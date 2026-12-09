<x-guest-layout>
    <div class="mb-8 text-center">
        <h1 class="text-2xl font-bold mb-1 text-[#182b49] dark:text-white">Create Agent Account</h1>
        <p class="text-[15px] text-[#8ba3b5] dark:text-gray-400">Once approved by Admin, your password will be emailed to you</p>
    </div>

    <form id="authForm" method="POST" action="{{ route('register') }}" class="space-y-4">
        @csrf

        {{-- Full Name --}}
        <div class="space-y-1.5">
            <label for="name" class="block text-[14px] font-bold text-[#182b49] dark:text-gray-200">Full Name</label>
            <input type="text" name="name" id="name" value="{{ old('name') }}" required autofocus placeholder="e.g. Rahul Sharma"
                class="block w-full rounded-lg border py-2.5 px-4 focus:outline-none focus:ring-1 sm:text-sm transition-colors bg-white border-[#d1d5db] text-gray-900 focus:ring-[#5da565] focus:border-[#5da565] dark:bg-slate-700/50 dark:border-slate-600 dark:text-white dark:focus:ring-[#5da565] dark:focus:border-[#5da565]"
            />
            @error('name') <p class="text-sm text-red-500 mt-1 font-medium">{{ $message }}</p> @enderror
        </div>

        {{-- Email Address --}}
        <div class="space-y-1.5">
            <label for="email" class="block text-[14px] font-bold text-[#182b49] dark:text-gray-200">Email Address (Gmail)</label>
            <input type="email" name="email" id="email" value="{{ old('email') }}" required placeholder="agent@gmail.com"
                class="block w-full rounded-lg border py-2.5 px-4 focus:outline-none focus:ring-1 sm:text-sm transition-colors bg-white border-[#d1d5db] text-gray-900 focus:ring-[#5da565] focus:border-[#5da565] dark:bg-slate-700/50 dark:border-slate-600 dark:text-white dark:focus:ring-[#5da565] dark:focus:border-[#5da565]"
            />
            @error('email') <p class="text-sm text-red-500 mt-1 font-medium">{{ $message }}</p> @enderror
        </div>

        {{-- Mobile Number (Optional) --}}
        <div class="space-y-1.5">
            <label for="mobile_number" class="block text-[14px] font-bold text-[#182b49] dark:text-gray-200">Mobile Number <span class="text-xs font-normal text-[#8ba3b5]">(Optional)</span></label>
            <input type="text" name="mobile_number" id="mobile_number" value="{{ old('mobile_number') }}" placeholder="e.g. 9876543210"
                class="block w-full rounded-lg border py-2.5 px-4 focus:outline-none focus:ring-1 sm:text-sm transition-colors bg-white border-[#d1d5db] text-gray-900 focus:ring-[#5da565] focus:border-[#5da565] dark:bg-slate-700/50 dark:border-slate-600 dark:text-white dark:focus:ring-[#5da565] dark:focus:border-[#5da565]"
            />
            @error('mobile_number') <p class="text-sm text-red-500 mt-1 font-medium">{{ $message }}</p> @enderror
        </div>

        <div class="flex items-center justify-between pt-3">
            <a href="{{ route('login') }}" class="text-sm font-semibold text-[#5da565] hover:text-[#4d8c52] transition-colors">
                Already registered?
            </a>

            <button type="submit" id="submitBtn" class="flex justify-center items-center rounded-lg py-2.5 px-6 text-[14px] font-bold text-white shadow-sm transition-all duration-300 bg-[#5da565] hover:bg-[#4d8c52] focus-visible:outline focus-visible:outline-[#5da565]">
                <span id="btnText">Request Access</span>
                <svg id="btnSpinner" class="hidden ml-2 h-4 w-4 animate-spin text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>
            </button>
        </div>
    </form>
</x-guest-layout>
