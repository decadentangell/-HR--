# -*- coding: utf-8 -*-
"""
Yandex Cloud Function: принимает заявку с лендинга (POST JSON)
и отправляет её письмом на почту через SMTP.

Настройка переменных окружения функции (Yandex Cloud Console -> ваша функция ->
Редактор -> Переменные окружения):

  SMTP_HOST      - обычно smtp.yandex.ru
  SMTP_PORT      - обычно 465
  SMTP_USER      - технический ящик-отправитель, например forms@rta-holding.ru
                   (или отдельный @yandex.ru, специально заведённый для отправки)
  SMTP_PASSWORD  - пароль приложения этого ящика (Яндекс.Почта -> Пароли приложений)
  MAIL_TO        - куда доставлять заявки, например hr@rta-holding.ru
"""
import json
import os
import smtplib
from email.mime.text import MIMEText
from email.header import Header

SMTP_HOST = os.environ.get('SMTP_HOST', 'smtp.yandex.ru')
SMTP_PORT = int(os.environ.get('SMTP_PORT', '465'))
SMTP_USER = os.environ.get('SMTP_USER', '')
SMTP_PASSWORD = os.environ.get('SMTP_PASSWORD', '')
MAIL_TO = os.environ.get('MAIL_TO', 'hr@rta-holding.ru')

# Разрешаем запросы с любого источника - при желании замените '*' на точный
# адрес вашего сайта (например 'https://hr-vector.ru') для большей строгости.
CORS_HEADERS = {
    'Access-Control-Allow-Origin': '*',
    'Access-Control-Allow-Methods': 'POST, OPTIONS',
    'Access-Control-Allow-Headers': 'Content-Type',
    'Content-Type': 'application/json; charset=utf-8',
}


def handler(event, context):
    method = (event.get('httpMethod') or 'POST').upper()

    # Preflight-запрос браузера перед основным POST
    if method == 'OPTIONS':
        return {'statusCode': 204, 'headers': CORS_HEADERS, 'body': ''}

    if method != 'POST':
        return {
            'statusCode': 405,
            'headers': CORS_HEADERS,
            'body': json.dumps({'error': 'method not allowed'}),
        }

    if not SMTP_USER or not SMTP_PASSWORD:
        return {
            'statusCode': 500,
            'headers': CORS_HEADERS,
            'body': json.dumps({'error': 'SMTP_USER/SMTP_PASSWORD не настроены'}),
        }

    try:
        raw_body = event.get('body') or '{}'
        # Yandex Cloud может присылать тело в base64, если isBase64Encoded=true
        if event.get('isBase64Encoded'):
            import base64
            raw_body = base64.b64decode(raw_body).decode('utf-8')
        data = json.loads(raw_body)
    except (TypeError, ValueError):
        return {
            'statusCode': 400,
            'headers': CORS_HEADERS,
            'body': json.dumps({'error': 'некорректный JSON'}),
        }

    name = (data.get('name') or '-').strip()
    contact = (data.get('phone') or data.get('contact') or '-').strip()
    company = (data.get('company') or '-').strip()
    vacancy = (data.get('vacancy') or '-').strip()
    source = (data.get('formId') or 'форма на сайте').strip()

    text = (
        f"Новая заявка с сайта ({source})\n\n"
        f"Имя: {name}\n"
        f"Телефон/e-mail: {contact}\n"
        f"Компания: {company}\n"
        f"Вакансия: {vacancy}\n"
    )

    msg = MIMEText(text, 'plain', 'utf-8')
    msg['Subject'] = Header('Новая заявка с сайта HR-ВЕКТОР', 'utf-8')
    msg['From'] = SMTP_USER
    msg['To'] = MAIL_TO

    try:
        with smtplib.SMTP_SSL(SMTP_HOST, SMTP_PORT, timeout=10) as server:
            server.login(SMTP_USER, SMTP_PASSWORD)
            server.sendmail(SMTP_USER, [MAIL_TO], msg.as_string())
    except Exception as e:
        return {
            'statusCode': 500,
            'headers': CORS_HEADERS,
            'body': json.dumps({'error': f'не удалось отправить письмо: {e}'}),
        }

    return {
        'statusCode': 200,
        'headers': CORS_HEADERS,
        'body': json.dumps({'ok': True}),
    }
