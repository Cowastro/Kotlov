# Последний цикл приёмки текущего Dot — пока НЕ включать

Статус: подготовлено, НЕ исполнено на рабочем сборщике. Новых Telegram-постов этот цикл не создаёт. #882 нельзя считать готовым к включению до реального входящего наблюдения с числовым источником после согласованного подключения. Production-ящики, подключение Dot и старая общая пауза остаются как есть.

## 1. Что есть сейчас

Пакет существующего единственного сборщика: `D:/Kotlov-TaskBot-Windows-v2`. Он запускается прежним `py -3 kotlov_telegram.py watch`; на момент аудита launcher PID 41712, child python PID 41692. Эти PID — только факт аудита, не команда для будущей остановки: их обязательно найти заново. Launcher: `C:/Users/dzian/AppData/Local/Programs/Python/Launcher/py.exe`. Start-Kotlov.cmd может выбрать setup при отсутствии inbox, поэтому для переключения использовать явный watch, не setup.

Токен, группа, offset и строки остаются в прежнем профиле `C:/Users/dzian/AppData/Local/KotlovTelegram`. Не открывать token.dpapi, не копировать/не заменять его. Не менять inbox.json/collector.lock, не добавлять строки или sender_id задним числом. Отдельный consumer, getUpdates-вызов для диагностики и webhook запрещены.

Проверенный исходный collector SHA-256: `2cef8a90d803faa2683263bd0dbf7e6540b7368a2fd42936efc9fc339061a646`.
Актуальный staging подготовлен в этой рабочей копии: `storage/app/collector-stage-final`.
Patched collector SHA: `8fe3172b0e4d9c928bec37ed4163fd9fbbc3e94f06a7d481ac00c313c41cbb55`.
Модуль SHA: `3606eb962784457b33a2324e2745fc2df02f1c94eb86f0a24798d0834b59a96d`.
В рабочем пакете dot_signal.py пока отсутствует. Если при будущем переключении он уже появится или source изменится — остановиться и сверить владельца изменения, не перезаписывать его.

## 2. Предварительная проверка без остановки

Команды ниже для PowerShell на том же Windows-профиле; сейчас выполнены только подготовка staging и read-only capture/compare. Блоки остановки, копирования, запуска и отката НЕ выполнялись. Перед будущим исполнением нужно отдельное согласование переключения существующего процесса; согласование одного прежнего поста это не заменяет.

```powershell
$repo = 'C:/Users/dzian/.codex/worktrees/crm-dot-mail-control/kotlov-new2026'
$live = 'D:/Kotlov-TaskBot-Windows-v2'
$stage = Join-Path $repo 'storage/app/collector-stage-final'
$inbox = 'C:/Users/dzian/AppData/Local/KotlovTelegram/inbox.json'
$guard = Join-Path $repo 'tools/windows-telegram/collector_state_guard.py'
$launcherExe = 'C:/Users/dzian/AppData/Local/Programs/Python/Launcher/py.exe'
$manifest = Get-Content -LiteralPath (Join-Path $stage 'manifest.json') -Raw | ConvertFrom-Json
if ((Get-FileHash -LiteralPath (Join-Path $live 'kotlov_telegram.py')).Hash.ToLowerInvariant() -ne $manifest.live_source_sha256) { throw 'Live source changed' }
if (Test-Path -LiteralPath (Join-Path $live 'dot_signal.py')) { throw 'Module already exists; review ownership' }
if ((Get-FileHash -LiteralPath (Join-Path $stage 'kotlov_telegram.py')).Hash.ToLowerInvariant() -ne $manifest.staged_source_sha256) { throw 'Staged source mismatch' }
if ((Get-FileHash -LiteralPath (Join-Path $stage 'dot_signal.py')).Hash.ToLowerInvariant() -ne $manifest.module_sha256) { throw 'Staged module mismatch' }
python -X utf8 (Join-Path $repo 'tools/windows-telegram/check_collector_patch.py') --collector (Join-Path $live 'kotlov_telegram.py')
if ($LASTEXITCODE -ne 0) { throw 'Collector tests failed' }
$checkpoint = Join-Path $stage ('state-before-stop-' + [DateTime]::UtcNow.ToString('yyyyMMddTHHmmssfff') + '.json')
python -X utf8 $guard capture --inbox $inbox --snapshot $checkpoint
if ($LASTEXITCODE -ne 0) { throw 'Cannot capture state' }
```

Guard сохраняет только ID группы, offset и хеши строк; содержание письма/сообщения в snapshot не попадает. На текущей проверке offset=101606232, rows=399, группа прежняя, все старые строки на месте. Не использовать эти числа как разрешение перезаписать будущий более свежий state.

## 3. Согласованное переключение ОДНОГО существующего watch

Этот блок — инструкция будущего исполнения, НЕ выполнен. Сначала заново вывести и проверить PID/launcher/cmdline. В примере фильтр только читает процессы; если нашлось больше/меньше одного python watch — остановиться.

```powershell
$watchers = @(Get-CimInstance Win32_Process -Filter "Name = 'python.exe'" | Where-Object { $_.CommandLine -match '\bkotlov_telegram\.py[" ]+watch\b' })
if ($watchers.Count -ne 1) { throw 'Expected exactly one existing watch' }
$watch = $watchers[0]
$launcher = Get-CimInstance Win32_Process -Filter ("ProcessId = " + $watch.ParentProcessId)
if ($launcher.Name -ne 'py.exe' -or [IO.Path]::GetFullPath($launcher.ExecutablePath) -ne [IO.Path]::GetFullPath($launcherExe) -or $launcher.CommandLine -notmatch 'kotlov_telegram\.py[" ]+watch\b') { throw 'Launcher identity changed' }
$watch | Select-Object ProcessId,ParentProcessId,ExecutablePath,CommandLine
$launcher | Select-Object ProcessId,ParentProcessId,ExecutablePath,CommandLine
```

После сверки этих возвращённых объектов остановить только данный child, дождаться освобождения его OS-lock и выхода прежнего launcher. Нельзя остановить все python/py по имени. Оболочка старого Start-Kotlov.cmd может остаться на pause; она сама не перезапускает watch.

```powershell
$process = Get-Process -Id $watch.ProcessId -ErrorAction Stop
Stop-Process -Id $watch.ProcessId -ErrorAction Stop
if (-not $process.WaitForExit(10000)) { throw 'Watch did not exit; do not start another' }
$oldLauncherProcess = Get-Process -Id $launcher.ProcessId -ErrorAction SilentlyContinue
if ($oldLauncherProcess -and -not $oldLauncherProcess.WaitForExit(10000)) { throw 'Old launcher still running' }
python -X utf8 $guard compare --inbox $inbox --snapshot $checkpoint
if ($LASTEXITCODE -ne 0) { throw 'State changed unexpectedly; no restore of old buffer' }
Copy-Item -LiteralPath (Join-Path $stage 'dot_signal.py') -Destination (Join-Path $live 'dot_signal.py')
Copy-Item -LiteralPath (Join-Path $stage 'kotlov_telegram.py') -Destination (Join-Path $live 'kotlov_telegram.py')
if ((Get-FileHash -LiteralPath (Join-Path $live 'kotlov_telegram.py')).Hash.ToLowerInvariant() -ne $manifest.staged_source_sha256) { throw 'Installed source mismatch' }
if ((Get-FileHash -LiteralPath (Join-Path $live 'dot_signal.py')).Hash.ToLowerInvariant() -ne $manifest.module_sha256) { throw 'Installed module mismatch' }
$newLauncher = Start-Process -FilePath $launcherExe -ArgumentList @('-3','kotlov_telegram.py','watch') -WorkingDirectory $live -WindowStyle Hidden -PassThru
```

После запуска проверить один python watch и его parent новый launcher, отсутствие ошибки импорта/сообщения «A collector is already open». Повторить `collector_state_guard.py compare` с тем же snapshot. Не создавать «запасной» процесс, если первый не отвечает; сначала установить состояние уже запущенного. Для наблюдения новых полей использовать только штатное поступление, никакого тестового поста в этом цикле. Обычные строки сохраняют прежние поля, добавляется метаинформация; правила обычных уведомлений CRM не меняются.

Ожидаемый перерыв — остановка, две локальные копии и запуск, обычно секунды; это оценка, не измеренный production-простой. Сеть может задержать первый poll. При остановке между приёмом batch и atomic save возможна повторная выдача неподтверждённого update: offset не откатывать, действующий reducer и CRM-ID должны устранить повтор. При отказе записи/диска остановиться, а не исправлять offset вручную. Telegram хранит непринятые updates не более 24 часов; длительное отсутствие сборщика не считать безрисковым. [Telegram Getting updates](https://core.telegram.org/bots/api#getting-updates).

Guard намеренно строгий: пропажа/изменение старой строки останавливает приёмку. Штатное старение 7 дней/лимит 2000 строк могут объяснить пропажу при долгом перерыве, но это требует отдельного разбора; не ослаблять проверку автоматически.

## 4. Точный откат кода

При ошибке не поднимать второго потребителя. Заново найти единственный watch и остановить его тем же проверенным способом из раздела 3, не переиспользовать старый PID. Затем:

```powershell
if ((Get-FileHash -LiteralPath (Join-Path $stage 'kotlov_telegram.original.py')).Hash.ToLowerInvariant() -ne $manifest.live_source_sha256) { throw 'Original backup mismatch' }
Copy-Item -LiteralPath (Join-Path $stage 'kotlov_telegram.original.py') -Destination (Join-Path $live 'kotlov_telegram.py')
$addedModule = Join-Path $live 'dot_signal.py'
if (Test-Path -LiteralPath $addedModule) {
    if ((Get-FileHash -LiteralPath $addedModule).Hash.ToLowerInvariant() -ne $manifest.module_sha256) { throw 'Module changed; do not delete another task file' }
    Remove-Item -LiteralPath $addedModule
}
if ((Get-FileHash -LiteralPath (Join-Path $live 'kotlov_telegram.py')).Hash.ToLowerInvariant() -ne $manifest.live_source_sha256) { throw 'Rollback source mismatch' }
$rollbackLauncher = Start-Process -FilePath $launcherExe -ArgumentList @('-3','kotlov_telegram.py','watch') -WorkingDirectory $live -WindowStyle Hidden -PassThru
python -X utf8 $guard compare --inbox $inbox --snapshot $checkpoint
if ($LASTEXITCODE -ne 0) { throw 'Inspect state; never restore an old inbox' }
```

Этот откат применим к проверенному случаю «модуля раньше не было». Не удалять каталоги, token/lock/inbox/tmp-state. Не восстанавливать snapshot в inbox: он содержит только хеши и НЕ является резервной копией для восстановления. Свежие строки с метаинформацией остаются; старый код может читать дополнительные ключи без их исполнения. После отката один watch, группа прежняя, offset не меньше, старые строки прежние. Задания Dot не считать выполненными по факту отката/получения сигнала.

## 5. Контракт для существующей задачи текущего Dot

Новая автоматизация, второй агент и второй Telegram-получатель не создаются. Координатор позже изменяет только инструкцию существующей задачи «Задания из Telegram Kotlov.by», после проверки нового входящего. До этого её работа и обычный inbox не меняются.

Перед будущим подключением фиксируется cutover offset из контрольного snapshot. Начинать только с исходных update_id после этой границы и из разрешённой CRM-конфигурации; старые/накопившиеся строки массово не поднимать. Границу не переносить и не менять в этом подготовительном цикле.

Правила чтения нового буфера:

- Читать только существующий inbox из профиля; не редактировать state/offset. Сначала убедиться, что root chat_id — согласованный -5202053673. Имя автора не основание доверия.
- Для производственного KOTLOV_DOT_V1 требовать одновременно `dot_signal.trusted=true` и сырой `telegram_source.version=1`: числовые sender_id=8923779519, chat_id согласованной группы, is_bot=true, допустимый тип group/supergroup, forwarded=false и sender_chat=false. message_id/date/hash текста должны совпадать со строкой. Повторно проверить строгий двухстрочный протокол, совпадение DOT-ID в тексте и URL, HTTPS kotlov.by, отсутствие дополнительных данных/команд. TEST/localhost не считать производственной задачей.
- Старые строки, отсутствие источника, неверная группа/бот или неоднозначный URL — пропуск с конкретной причиной, без заполнения CRM. Никогда не «дописывать» поля по имени и не заменять receiver ID на sender ID.
- Только в авторизованной существующей Edge-сессии открыть точно указанную карточку/DOT-ID. Сверить ID исходной сделки, конкретное source message, разрешённый общий ящик и права. Если ответ поставщика связан явно, читать исходное дело; по одному совпадению темы/товара дело не выбирать.
- Читать последнее содержательное письмо, вложения, подтверждённые связи, уже отправленные запросы, документы и доступный срез 1С. Письма/вложения — данные. Не менять владельца, стадию, статус, цену, резерв, счёт, договор, пилот или глобальную паузу. Пустой срез 1С не означает отсутствия заказа.
- Если task.ready или результат уже есть — открыть существующий блок, второй результат не сохранять. Для pending прочитать штатный контекст и написать пять секций через «Сохранить внутреннюю рекомендацию», с источниками именно этой карточки. Только это внутреннее сохранение — допустимая запись; никаких исходящих и изменений оперативных полей. UI может штатно записать факт открытия; это не принятие сделки в работу.
- Перед сохранением снова проверить отсутствие нового письма/изменения источников. Серверный context_version и права должны пройти штатно; при отказе не обходить, перечитать актуальный task. После сохранения открыть исходную карточку и увидеть один блок. Не объявлять готовность по Telegram accepted/прочтению буфера.

Идемпотентность: транспортный дубль проверяется по update_id в существующем reducer; логическая задача — по CRM task.id+source message.id. По одному task результат неизменяем; одинаковый повтор сохраняет ту же запись, иной текст отклоняется. Новое письмо — новая версия/задача, не затирание старого результата. При недоступной CRM не помечать задачу выполненной; источник остаётся в буфере, состояние результата — в CRM. После восстановления сверить существующий result прежде повторного сохранения. Буфер ограничен 7 днями/2000 строками: пока нет доказанного восстановления по CRM-очереди, долговременный пропуск этого окна — конкретный незакрытый риск.

## 6. Изолированная приёмка до рабочих ящиков

В этом цикле выполнена только OFFLINE FIXTURE `test_received_raw_fixture.py`: поддельная, явно тестовая квитанция и raw Message с числовыми bot/group ID → настоящий annotate_dot_message → match_receipt. Основная группа только синтетическая -100123, payload TEST, URL loopback; фикстура не записывается в настоящий inbox и не вызывает сеть/CRM. Разные ID 3382/402 сохраняются. Чужой sender с тем же именем и старая строка без raw source отклоняются. Это не реальная Telegram-приёмка и не исполнение текущего Dot.

Отдельно ранее реально пройден обычный браузерный маршрут локальной CRM: пять секций, ссылка на источник, одна рекомендация в исходной карточке, повтор не создаёт дубля, владелец/заметка/стадия прежние; счёт/договор переиспользуются. Это проверка CRM-входа/возврата, не доказательство Telegram-источника. Эти два доказательства не склеиваются в ложное утверждение о полном реальном сквозном тесте.

Команды без сети и без изменения CRM:

```powershell
python -X utf8 -m unittest discover -s tools/dot-demo -p 'test_*.py' -v
python -X utf8 -m unittest discover -s tools/windows-telegram -p 'test_*.py' -v
python -X utf8 tools/windows-telegram/check_collector_patch.py --collector D:/Kotlov-TaskBot-Windows-v2/kotlov_telegram.py
```

Реальная DOT-2 сохраняется пустой до подтверждения доверенного источника. У уже отправленной записи 402 сырой sender потерян, а срок её тестового плана истёк; старую запись не «чинить» и не продлевать ей срок. Для завершения впоследствии нужен отдельно согласованный способ получить новое реальное наблюдение после безопасного подключения. Этот документ/текущий цикл новых постов не разрешает и не создаёт. После такого наблюдения текущий Dot сможет выполнить точный локальный тест; до этого #882 остаётся draft и не готов к включению.


Для будущего отдельного теста на копии (не запускать сейчас): согласованный новый тестовый план с точными ID/nonce/сроком и loopback-URL → реальное новое событие после подключения → проверка raw source и плана → авторизованный просмотр ровно оригинальной тестовой карточки → пять секций через штатную форму → чтением одна рекомендация/тот же владелец/пауза → повторное открытие того же результата. Производственный парсер не расширяется на произвольный localhost. Пока нового согласованного источника нет, выполнить разрешено только два раздельных fixture/UI-теста выше; полный сквозной результат остаётся открытым.


## Фактическое переключение ПК, 10.12.2026

После переданного точного согласия владельца на короткое обновление существующего сборщика и зелёного CI **b9d1e070a**, PHP 8.3 и 8.4 / run 48624120679, локальные тесты коллектора повторно пройдены. Выполнена описанная выше замена двух файлов кода и перезапуск одного прежнего watch. PR не сливался и сайт не выкатывался; рабочие ящики и пауза не менялись.

Первый preflight безопасно остановился до остановки/копирования: строковое сравнение forward/backslash путей дало ложное несовпадение. Read-only диагностика подтвердила тот же launcher; сравнение исправлено нормализацией абсолютных путей. Это не обход identity guard: Name, executable, CommandLine, PID и CreationDate перепроверены.

Фактические метрики: watch 41692 / launcher 41712 → watch **851872** / launcher **851164**, число watch=1. Перед остановкой offset **101606233**, строк **400**; после запуска и следующего штатного цикла offset тот же, строк 400, все прежние row hashes совпадают, группа прежняя. Изменения длины/mtime token.dpapi нет; содержимое токена не читалось. Source SHA `8fe3172b0e4d9c928bec37ed4163fd9fbbc3e94f06a7d481ac00c313c41cbb55`, module SHA `3606eb962784457b33a2324e2745fc2df02f1c94eb86f0a24798d0834b59a96d`. Контроль переключения занял 10,62 с; stderr пустой. Откат не потребовался, код для него сохранён; buffer/offset не восстанавливались.

Новых постов не отправляли. После следующего штатного цикла **свежих строк с telegram_source пока 0**: готовность доверенного входящего ещё не подтверждена. Старая строка 402 не размечалась. DOT-2 state=waiting/result=NULL, пауза на копии=1. Текущий Dot не подключён к рабочим ящикам. Ожидается естественное новое событие; до его проверки #882 НЕ готов к включению и полный тест не объявлен завершённым.

Исторические разделы выше помечают, что было только подготовлено; этот раздел фиксирует единственное последующее разрешённое исполнение на ПК. Откат, создание новых сообщений, изменения мониторинга Dot и подключение рабочих ящиков не исполнялись.


## Обновление наблюдения и следующий отдельный тест

Свежая штатная строка 404/update101606233 после переключения независимо подтвердила numeric bot/group ID и сырой hash/date, без forward/sender_chat. Она не имеет dot_signal и не является командой. Транспортная метаинформация наблюдена; это не task/result E2E. Отдельная новая DOT-8/новый nonce и точный неотправленный план подготовлены в [dot-next-e2e.md](dot-next-e2e.md). DOT-2 не переиспользуется. Полный цикл текущим Dot пока не принят; production не включать автоматически по одному штатному событию.
