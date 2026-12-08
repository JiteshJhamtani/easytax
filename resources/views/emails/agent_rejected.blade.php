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
        .info-box { background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 16px 20px; margin: 20px 0; color: #991b1b; }
        .footer { background-color: #0f172a; padding: 22px 30px; text-align: center; color: #94a3b8; font-size: 13px; }
    </style>
</head>
<body>
    <div class="wrapper">
        <div class="header">
            <img src="{{ asset('assets/images/logo11.png') }}" alt="EasyTax Logo">
        </div>
        <div class="body">
            <p>Namaste {{ $agentRequest->name }},</p>
            <p>Thank you for your interest in joining the EasyTax Agent Portal. Unfortunately, your agent registration request for <strong>{{ $agentRequest->email }}</strong> was not approved at this time.</p>

            @if($agentRequest->rejection_reason)
                <div class="info-box">
                    <strong>Reason:</strong> {{ $agentRequest->rejection_reason }}
                </div>
            @endif

            <p>If you believe this was in error or need assistance, please contact our support team.</p>
        </div>
        <div class="footer">
            &copy; {{ date('Y') }} EasyTax. All rights reserved.
        </div>
    </div>
</body>
</html>
