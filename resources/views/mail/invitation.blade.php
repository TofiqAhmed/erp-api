<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
</head>
<body style="margin:0;padding:24px 12px;background:#f4f4f5;font-family:Arial,sans-serif;color:#3f3f46;">
    <table role="presentation" width="100%" style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:8px;">
        <tr>
            <td style="padding:32px;font-size:15px;line-height:1.6;">
                <p style="margin:0 0 24px;text-align:center;">
                    <img src="{{ $message->embed(public_path('images/logo.png')) }}" alt="{{ config('app.name') }}" height="80" style="height:80px;width:auto;">
                </p>
                <h1 style="font-size:18px;color:#18181b;">Hello!</h1>
                <p>{{ $inviterName }} invited you to join {{ config('app.name') }}.</p>
                @if ($note !== null)
                    <p style="white-space:pre-line;">{{ $note }}</p>
                @endif
                <p style="text-align:center;margin:28px 0;">
                    <a href="{{ $url }}" style="display:inline-block;padding:12px 24px;background:#18181b;color:#ffffff;text-decoration:none;border-radius:6px;">Accept invitation</a>
                </p>
                <p>This link expires in 7 days.</p>
                <p style="font-size:12px;color:#71717a;word-break:break-all;">If the button does not work, open this link: <a href="{{ $url }}">{{ $url }}</a></p>
            </td>
        </tr>
    </table>
</body>
</html>
