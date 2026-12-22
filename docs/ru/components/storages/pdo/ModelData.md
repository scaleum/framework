[Вернуться к оглавлению](../../index.md)

[EN](../../../../en/components/storages/pdo/ModelData.md) | [UK](../../../../uk/components/storages/pdo/ModelData.md) | **RU**
# ModelData

Контейнер `Scaleum\Storages\PDO\ModelData` наследует `AttributeContainer`. Метод `toArray()` рекурсивно преобразует вложенные объекты и модели в массивы.

## Методы

| Подпись                               | Возвращаемый тип | Доступ    | Назначение |
| ------------------------------------- | ---------------- | --------- | ---------- |
| `__construct(array $attributes = [], bool $naturalize = true)` | - | public | По умолчанию вызывает `ArrayHelper::naturalize()`. Вызов `new ModelData($attributes, false)` сохраняет исходные типы. |
| `toArray(): array`                    | `array`          | public    | Возвращает массив атрибутов, предварительно нормализуя каждое значение через `normalizeValue()`.                                  |
| `isEmpty(): bool`                     | `bool`           | public    | Определяет, пустой ли контейнер (проверяет количество атрибутов через `getAttributeCount()`).                                     |
| `normalizeValue(mixed $value): mixed` | `mixed`          | protected | Рекурсивно нормализует значения: разворачивает вложенные `ModelData`, `ModelAbstract`, объекты с методом `toArray()` или массивы. |

## Алгоритм `normalizeValue()`

1. **Вложенный `ModelData`** → возвращает `$value->toArray()`.
2. **Вложенная модель (`ModelAbstract`)** → использует `$value->getData()->toArray()`.
3. **Объект с методом `toArray()`** → вызывает его.
4. **Массив** → применяет нормализацию ко всем элементам рекурсивно.
5. **Прочие значения** → возвращает «как есть».

## Пример использования

```php
<?php

declare(strict_types=1);

use Scaleum\Storages\PDO\ModelData;

// Входные данные (могут содержать под‑массивы и объекты‑модели)
$raw = [
    'id'       => 42,
    'name'     => 'Alice',
    'settings' => [
        'notifications' => true,
    ],
];

$modelData = new ModelData($raw); // переменная lowerCamelCase

// Конвертация к массиву (при необходимости рекурсивно преобразует вложенные объекты)
print_r($modelData->toArray());

// Проверка, что контейнер не пуст
if (! $modelData->isEmpty()) {
    // ...
}
```

## Практические советы

* **Immutable‑подход**: не изменяйте массив атрибутов напрямую — используйте методы `AttributeContainer` (`setAttribute()`, `getAttribute()`) для контроля целостности.
* **Вложенные структуры**: если ваша модель содержит вложенные модели/объекты, `ModelData` автоматически «сплющит» их, делая JSON‑сериализацию простой.
* **Функциональное хранение**: `ModelData` удобно хранить в качестве отдельного свойства модели (`getData()`), не смешивая бизнес‑логику с данными.

[Вернуться к оглавлению](../../index.md)
