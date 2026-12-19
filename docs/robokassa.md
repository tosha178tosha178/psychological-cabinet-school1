# Оплата пакетов PsySpace через Robokassa

По умолчанию оплата выключена. При отсутствии настроек витрина сохраняет прежний сценарий заявки. Школьные договоры и демо не затрагиваются.

1. Зарегистрируйте магазин самозанятого для https://psysbor1.ru/psyspace/vitrina.html. Уточните у Robokassa условия для продажи доступа к собственной платформе. До приёма денег настройте чеки НПД и проверьте, достаточно ли Description для выбранной схемы. Код не отправляет Receipt. Проверьте оферту, контактные данные, порядок активации и возвратов.
2. Установите файлы из рабочей ветки. Выполните в базе витрины один раз

```sql
CREATE TABLE IF NOT EXISTS psyspace_rk_orders (
 id BIGINT UNSIGNED PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 mode ENUM('test','live') NOT NULL,
 plan VARCHAR(24) NOT NULL,
 amount INT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 paid_at TIMESTAMP NULL DEFAULT NULL,
 INDEX rk_history(user_id,mode,paid_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

3. В технических настройках выберите SHA256. Используйте основной ResultURL, без ResultURL2. Укажите адреса с параметрами запроса.

| Поле | Метод | Адрес |
| --- | --- | --- |
| ResultURL | POST | https://psysbor1.ru/psyspace/api/robokassa.php?action=result |
| SuccessURL | GET | https://psysbor1.ru/psyspace/store/?payment=success |
| FailURL | GET | https://psysbor1.ru/psyspace/store/?payment=fail |

4. Только на сервере в массив настроек psyspace/api/config.php добавьте ключ ниже рядом с db. Не заменяйте существующие настройки. Убедитесь, что веб-сервер запрещает доступ к config.php. Не сохраняйте значения в Git, логах или чате.

```php
'robokassa' => [
    'mode' => 'test',
    'login' => '', // Идентификатор магазина
    'test_user_id' => 0, // Ваш id из psyspace_store_users, не max_user_id
    'test' => ['password1'=>'', 'password2'=>''],
    'live' => ['password1'=>'', 'password2'=>''],
],
```

5. Для теста заполните только login, test_user_id и пару тестовых паролей. Откройте профиль через MAX в том же браузере. Тестовые кнопки появятся только у выбранного пользователя. Проверьте успешную и отменённую оплату. В истории должна быть одна строка успешной оплаты. Проверьте ответ ResultURL OK с номером заказа. Переход на SuccessURL сам по себе не подтверждает оплату. Тестовые операции не отправляют сообщения в MAX.
6. После проверки магазина и по решению владельца заполните отдельную пару рабочих паролей и смените mode на live. Не меняйте режим при незавершённых платежах. Для отключения выберите off, учитывая, что это отключит и подтверждения. Сверяйте оплаты с кабинетом Robokassa.

Платёж за конкретный пакет не пополняет баланс. После серверного подтверждения в профиле появляется оплата, а покупателю отправляется уведомление MAX без повторной отправки при дубликате. Активация пакета и возвраты ручные. Для проверки оплаченных заказов администратором

```sql
SELECT id,user_id,plan,amount,paid_at FROM psyspace_rk_orders
WHERE mode='live' AND paid_at IS NOT NULL ORDER BY paid_at DESC;
```
