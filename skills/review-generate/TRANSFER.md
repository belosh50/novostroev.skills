# Передача отзывов по SSH

Сервер сбора формирует reviews.json. Сервер сайта принимает JSON из stdin командой utils/receive-reviews.php под PHP CLI с окружением сайта (включая mbstring). Скрипт находится вне web. Пакет ограничен 8 МиБ. Для большего архива передавай части с теми же идентификаторами записей и той же структурой пакета.

## Публикация на novostroev.ru

Сформируй batch.json из записей текущего запроса для novostroev.ru. В shell Linux передай пакет на основной сервер командой:

    ssh -T -o BatchMode=yes -o StrictHostKeyChecking=yes nv 'sudo -n -u www-root env HTTP_HOST=novostroev.ru /usr/bin/php /var/www/www-root/data/www/novostroev.ru/public_html/current/utils/receive-reviews.php' < batch.json

Для проверки без публикации добавь --validate после имени PHP-файла внутри удалённой команды. После публикации проверь запись по возвращённому ID на странице ЖК основного сайта.

## Проверенный запуск на dev.novostroev.ru

Приёмник разворачивается из ветки main репозитория belosh50/devnv по пути utils/receive-reviews.php. Для публикации на dev сформируй пакет только из записей текущего запроса, сохранив их UUID. В shell с перенаправлением stdin отправь этот пакет командой:

    ssh -T -o BatchMode=yes -o StrictHostKeyChecking=yes devnv 'docker exec -i -u 1010:1010 -e HTTP_HOST=dev.novostroev.ru dev-novostroev-php-1 php /var/www/www-root/data/www/novostroev.ru/public_html/current/utils/receive-reviews.php' < batch.json

Здесь batch.json — выбранные записи в формате schema_version и reviews. После ответа проверь каждую запись на dev по возвращённому ID.

## Подтверждение приёма пакета

Код выхода 0 и JSON с результатом каждой записи подтверждают приём. published означает создание одобренного отзыва, existing означает, что запись с этим UUID уже существует. Сохраняй пакет до подтверждения. После обрыва связи или частичного импорта повтори передачу с прежними UUID. Изменение текста уже принятой записи требует отдельного редактирования. Ошибку Object mismatch исправь сверкой URL и ID в целевой базе.

## Проверка до подключения

    php skills/review-generate/receive-reviews.php --validate < batch.json

Команда проверяет структуру записей без подключения к Битриксу. При реальной отправке приёмник сверяет URL с моделью активного ЖК и сохраняет текст и имя автора. Новым элементам сразу выставляется значение Y свойства review_show.
