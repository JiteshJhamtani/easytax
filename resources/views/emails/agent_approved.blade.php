<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <style>
        body { font-family: 'Inter', 'Helvetica Neue', Helvetica, Arial, sans-serif; background-color: #f4f7fa; margin: 0; padding: 20px; }
        .wrapper { max-width: 600px; margin: 0 auto; background: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 10px 25px rgba(0,0,0,0.05); }
        .header { background-color: #ffffff; padding: 24px 30px; text-align: center; border-bottom: 3px solid #1e9c5d; }
        .header img { max-width: 160px; height: auto; }
        .body { padding: 36px 30px; color: #334155; line-height: 1.6; font-size: 15px; }
        .banner { background-color: #1e9c5d; color: #ffffff; padding: 14px; text-align: center; border-radius: 8px; font-weight: 700; font-size: 17px; margin-bottom: 24px; }
        .info-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 18px 20px; margin: 20px 0; }
        .info-row { margin-bottom: 10px; font-size: 15px; }
        .info-row:last-child { margin-bottom: 0; }
        .label { color: #64748b; font-weight: 600; display: inline-block; width: 150px; }
        .value { color: #0f172a; font-weight: 700; }
        .cta { text-align: center; margin: 28px 0 12px; }
        .btn { display: inline-block; background-color: #1e9c5d; color: #ffffff !important; text-decoration: none; padding: 14px 28px; border-radius: 8px; font-weight: 700; font-size: 15px; }
        .footer { background-color: #0f172a; padding: 22px 30px; text-align: center; color: #94a3b8; font-size: 13px; }
    </style>
</head>
<body>
    <div class="wrapper">
        <div class="header">
            <img src="{{ asset('assets/images/logo11.png') }}" alt="EasyTax Logo">
        </div>
        <div class="body">
            <div class="banner">Welcome! You Are Now an EasyTax Agent</div>
            <p>Namaste {{ $agent->name }},</p>
            <p>Your EasyTax Agent Portal account has been created and activated. Use your User ID / Login Email and Password below to sign in:</p>

            <div class="info-box">
                <div class="info-row"><span class="label">Agent User ID:</span> <span class="value">{{ $agent->agent_code }}</span></div>
                <div class="info-row"><span class="label">Login Email:</span> <span class="value">{{ $agent->email }}</span></div>
                <div class="info-row"><span class="label">Password:</span> <span class="value">{{ $plainPassword }}</span></div>
            </div>

            <div class="cta">
                <a href="{{ route('login') }}" class="btn">Login to Agent Portal</a>
            </div>
            <p style="font-size: 13px; color: #64748b; text-align: center;">For security, please change your password from your Profile page after logging in.</p>
        </div>
        <div class="footer">
            &copy; {{ date('Y') }} EasyTax. All rights reserved.
        </div>
    </div>
</body>
</html>
