<?php

declare(strict_types=1);

# local/php_interface/init.php — тонкая точка подключения, без конфигурации и сборки сервисов.
# Файл загружается только с прологом. vendor/autoload.php подключается в bitrix/.settings.php до return [...].
#region Connect handlers
require __DIR__ . '/handlers.php';
#endregion Connect handlers
