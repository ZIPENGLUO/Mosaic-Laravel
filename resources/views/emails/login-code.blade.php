<!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Mosic 登录验证码</title>
</head>
<body style="margin:0;padding:24px;background:#fcf9f6;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'PingFang SC','Microsoft YaHei',sans-serif;color:#1b1b1b;">
  <div style="max-width:520px;margin:0 auto;background:#ffffff;border:1px solid #e7e2dc;border-radius:16px;padding:28px;">
    <div style="font-size:20px;font-weight:700;color:#d97757;margin-bottom:8px;">Mosic 家庭智能财务管家</div>
    <p style="font-size:14px;line-height:1.7;color:#4a4540;margin:0 0 18px;">
      您好，您正在通过邮箱验证码登录 Mosic（若该邮箱尚未注册，验证成功后将自动为您创建账号）。请在页面输入以下 6 位数字验证码：
    </p>
    <div style="text-align:center;margin:20px 0;padding:16px;background:#fcf9f6;border:1px dashed #d97757;border-radius:12px;">
      <span style="font-size:32px;font-weight:700;letter-spacing:8px;color:#1b1b1b;font-family:Consolas,Monaco,monospace;">{{ $code }}</span>
    </div>
    <p style="font-size:13px;line-height:1.6;color:#6e675f;margin:0;">
      • 验证码有效期为 <strong>{{ $ttlMinutes }} 分钟</strong>，验证成功或连续输错 5 次后自动失效。<br />
      • 如非本人操作，请直接忽略此邮件，切勿将验证码泄露给他人。
    </p>
  </div>
</body>
</html>
