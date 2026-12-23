<?php

namespace yamaguchi\regionsync\models\availability;

/**
 * DTO — результат расчёта наличия товара
 */
class AvailabilityResult
{
    /** Город или модуль не определён: не подменять регион старым общим остатком. */
    const AVAILABILITY_UNKNOWN = 'unknown';
    /** Полноценное наличие на складе */
    const AVAILABILITY_ON_MAIN = 'main';
    /** Наличие в шоу-руме */
    const AVAILABILITY_ON_SHOWROOM = 'showroom';
    /** Уточняйте по телефону (мало товара) */
    const AVAILABILITY_CHECK = 'check';
    /** Нет в наличии */
    const AVAILABILITY_NO = 'no';
    /** Предзаказ */
    const AVAILABILITY_PREORDER = 'preorder';
    /** Снят с производства */
    const AVAILABILITY_DISCONTINUED = 'discontinued';

    /** Доставка из региона */
    const DELIVERY_FROM_REGION = 'region';
    /** Доставка из Москвы */
    const DELIVERY_FROM_MOSCOW = 'moscow';

    /** @var string Статус наличия */
    public $availability = self::AVAILABILITY_NO;

    /** @var int|null Количество для уточнения (ровно 2 шт., иначе null). */
    public $value;

    /** @var bool Есть ли тест-драйв/шоу-рум */
    public $hasTestDrive = false;

    /** @var string|null Откуда доставка: 'moscow' или null */
    public $deliveryFrom;

    /** @var int Остаток на основных складах выбранного города. */
    public $quantity = 0;
    /** @var int Остаток московского основного склада. */
    public $moscowQuantity = 0;
    /** @var int Витринные образцы выбранного города (не продажный остаток). */
    public $showroomQuantity = 0;

    public function getOrderableQuantity(): int
    {
        if (!$this->isAvailable()) {
            return 0;
        }
        return $this->quantity > 0 ? $this->quantity : $this->moscowQuantity;
    }

    /** City-only title: Moscow delivery must not look like stock in the selected city. */
    public function getCityTitle(): string
    {
        if (in_array($this->availability, [self::AVAILABILITY_UNKNOWN, self::AVAILABILITY_DISCONTINUED, self::AVAILABILITY_PREORDER], true)) {
            return $this->getTitle();
        }
        if ($this->quantity > 0) {
            return $this->availability === self::AVAILABILITY_CHECK ? 'Уточняйте по телефону' : 'Есть в наличии';
        }
        return $this->hasTestDrive ? 'Витринный образец' : 'Нет в наличии';
    }

    public function toArray(): array
    {
        return [
            'availability'  => $this->availability,
            'value'         => $this->value,
            'hasTestDrive'  => $this->hasTestDrive,
            'deliveryFrom'  => $this->deliveryFrom,
            'quantity' => $this->quantity,
            'moscowQuantity' => $this->moscowQuantity,
            'showroomQuantity' => $this->showroomQuantity,
        ];
    }

    /**
     * Человекочитаемое название статуса
     */
    public function getTitle(): string
    {
        switch ($this->availability) {
            case self::AVAILABILITY_UNKNOWN:    return 'Уточняйте наличие';
            case self::AVAILABILITY_DISCONTINUED: return 'Снят с производства';
            case self::AVAILABILITY_PREORDER:     return 'Предзаказ';
            // Ровно 2 шт. — уточняйте наличие; 1 шт. считается обычным наличием.
            case self::AVAILABILITY_CHECK:        return 'Уточняйте по телефону';
        }

        // Если в регионе нет, но есть доставка из Москвы
        if (
            $this->availability === self::AVAILABILITY_NO
            && $this->deliveryFrom === self::DELIVERY_FROM_MOSCOW
        ) {
            return 'есть доставка из Москвы';
        }

        if ($this->availability === self::AVAILABILITY_NO && $this->hasTestDrive) {
            return 'Витринный образец';
        }

        return $this->isAvailable() ? 'Есть в наличии' : 'Нет в наличии';
    }

    /**
     * Можно ли купить товар прямо сейчас?
     */
    public function isAvailable(): bool
    {
        // Доставка из Москвы тоже считается «доступным» (можно заказать)
        if (
            $this->availability === self::AVAILABILITY_NO
            && $this->deliveryFrom === self::DELIVERY_FROM_MOSCOW
        ) {
            return true;
        }

        return in_array($this->availability, [
            self::AVAILABILITY_ON_MAIN,
            self::AVAILABILITY_ON_SHOWROOM,
            self::AVAILABILITY_CHECK
        ]);
    }
}
