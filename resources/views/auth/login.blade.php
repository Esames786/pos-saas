@extends('layouts.auth')

@section('title', __('auth.login_title'))

@section('content')
<div class="main-wrapper">
    <div class="account-content">
        <div class="login-wrapper login-new">
            <div class="row w-100">
                <div class="col-lg-5 mx-auto">
                    <div class="login-content user-login">
                        <div class="login-logo">
                            <img src="{{ asset('images/bingoo_new/bingoo-login-main-logo.webp') }}" alt="Bingoo" style="max-width:220px;height:auto;">
                            <a href="javascript:void(0);" class="login-logo logo-white">
                                <img src="{{ asset('images/bingoo_new/bingoo-login-main-logo.webp') }}" alt="Bingoo" style="max-width:220px;height:auto;">
                            </a>
                        </div>

                        <form method="POST" action="{{ url('/login') }}" id="loginForm">
                            @csrf

                            <div class="card">
                                <div class="card-body p-5">
                                    <div class="login-userheading">
                                        <h3>{{ __('auth.login_title') }}</h3>
                                        <h4>{{ __('auth.login_subtitle') }}</h4>
                                    </div>

                                    @if ($errors->any())
                                        <div class="alert alert-danger">
                                            {{ $errors->first() }}
                                        </div>
                                    @endif

                                    @if (session('status'))
                                        <div class="alert alert-success">
                                            {{ session('status') }}
                                        </div>
                                    @endif

                                    <div class="mb-3">
                                        <label class="form-label">
                                            {{ __('auth.email') }} <span class="text-danger">*</span>
                                        </label>
                                        <div class="input-group">
                                            <input type="email" name="email" value="{{ old('email') }}" class="form-control border-end-0" required autofocus>
                                            <span class="input-group-text border-start-0">
                                                <i class="ti ti-mail"></i>
                                            </span>
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label class="form-label">
                                            {{ __('auth.password_label') }} <span class="text-danger">*</span>
                                        </label>
                                        <div class="pass-group">
                                            <input type="password" name="password" class="pass-input form-control" required>
                                            <span class="ti toggle-password ti-eye-off text-gray-9"></span>
                                        </div>
                                    </div>

                                    <div class="form-login authentication-check">
                                        <div class="row">
                                            <div class="col-12 d-flex align-items-center justify-content-between">
                                                <div class="custom-control custom-checkbox">
                                                    <label class="checkboxs ps-4 mb-0 pb-0 line-height-1 fs-16 text-gray-6">
                                                        <input type="checkbox" name="remember" value="1">
                                                        <span class="checkmarks"></span>{{ __('auth.remember_me') }}
                                                    </label>
                                                </div>

                                                <div class="text-end">
                                                    @if(app()->bound('tenant'))
                                                        <a class="text-orange fs-16 fw-medium" href="{{ url('/forgot-password') }}">
                                                            {{ __('auth.forgot_password') }}
                                                        </a>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="form-login">
                                        <button type="submit" class="btn btn-primary w-100">
                                            {{ __('auth.sign_in') }}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </form>
                        <script>
                            // PAGE-EXPIRED-1: one press signs in. A second press (or Enter) while the dashboard loads used to
                            // send the old token and show "Page Expired" although the user was already signed in.
                            (function () {
                                var form = document.getElementById('loginForm');
                                if (!form) { return; }
                                var btn = form.querySelector('button[type=submit]');
                                var label = btn ? btn.innerHTML : '';
                                form.addEventListener('submit', function (e) {
                                    if (form.getAttribute('data-sent') === '1') { e.preventDefault(); return; }
                                    form.setAttribute('data-sent', '1');
                                    if (btn) { btn.disabled = true; btn.textContent = @json(__('auth.signing_in')); }
                                });
                                // Back to this page from the browser history: the button works again.
                                window.addEventListener('pageshow', function () {
                                    form.removeAttribute('data-sent');
                                    if (btn) { btn.disabled = false; btn.innerHTML = label; }
                                });
                            })();
                        </script>
                    </div>

                    <div class="my-4 d-flex justify-content-center align-items-center copyright-text">
                        <p>Copyright &copy; {{ date('Y') }} {{ config('app.name') }}</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
