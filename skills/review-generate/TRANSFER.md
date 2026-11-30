# Передача отзывов по SSH

Сервер сбора формирует reviews.json. Сервер сайта принимает JSON из stdin командой utils/receive-reviews.php под PHP CLI с окружением сайта (включая mbstring). Скрипт находится вне web. Пакет ограничен 8 МиБ. Для большего архива передавай части с теми же идентификаторами записей и той же структурой пакета.

## Проверенный запуск на dev.novostroev.ru

Приёмник разворачивается из ветки main репозитория belosh50/devnv по пути utils/receive-reviews.php. Для публикации на dev сформируй пакет только из записей текущего запроса, сохранив их UUID. В shell с перенаправлением stdin отправь этот пакет командой:

    ssh -T -o BatchMode=yes -o StrictHostKeyChecking=yes devnv 'docker exec -i -u 1010:1010 -e HTTP_HOST=dev.novostroev.ru dev-novostroev-php-1 php /var/www/www-root/data/www/novostroev.ru/public_html/current/utils/receive-reviews.php' < batch.json

Здесь batch.json — выбранные записи в формате schema_version и reviews. После ответа проверь каждую запись на dev по возвращённому ID.

## Однократная настройка другого сервера

Размести приёмник вместе с проектом на сервере сайта. Выдели сервисного пользователя с правом запуска PHP и доступа к окружению Битрикса. Для отправителя создай отдельную пару SSH-ключей. На сервере сайта добавь публичный ключ в authorized_keys этого пользователя с ограничением команды (пути замени фактическими):

    restrict,command="/usr/bin/php /srv/novostroev/utils/receive-reviews.php" ssh-ed25519 ПУБЛИЧНЫЙ_КЛЮЧ

На сервере сбора настрой SSH-алиас reviews-production с HostName, User, IdentityFile и IdentitiesOnly yes. Сверь отпечаток SSH-сервера с администратором и внеси ключ сервера в known_hosts.

## Отправка с сервера сбора

Из папки со сформированным пакетом в shell Linux:

    ssh -T -o BatchMode=yes -o StrictHostKeyChecking=yes -o ConnectTimeout=15 reviews-production < reviews.json

Используй эту команду после успешной записи пакета. Код выхода 0 и JSON с результатом каждой записи подтверждают приём. published означает создание одобренного отзыва, existing означает, что запись с этим UUID уже существует. Сохраняй пакет до подтверждения. После обрыва связи или частичного импорта повтори передачу с прежними UUID. Изменение текста уже принятой записи требует отдельного редактирования. Ошибку Object mismatch исправь сверкой URL и ID в целевой базе.

## Проверка до подключения

    php utils/receive-reviews.php --validate < skills/review-generate/reviews.json

Команда проверяет структуру записей без подключения к Битриксу. При реальной отправке приёмник сверяет URL с моделью активного ЖК и сохраняет текст и имя автора. Новым элементам сразу выставляется значение Y свойства review_show.
