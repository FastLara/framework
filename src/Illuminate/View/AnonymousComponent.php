<?php

namespace Illuminate\View;

class AnonymousComponent extends Component
{
    /**
     * The component view.
     *
     * @var string
     */
    protected $view;

    /**
     * The component data.
     *
     * @var array
     */
    protected $data = [];

    /**
     * Create a new anonymous component instance.
     *
     * @param  string  $view
     * @param  array  $data
     */
    public function __construct($view, $data)
    {
        $this->view = $view;
        $this->data = $data;
    }

    /**
     * Get the view / view contents that represent the component.
     *
     * @return string
     */
    public static function resolve($data)
    {
        if (static::$componentsResolver) {
            return call_user_func(static::$componentsResolver, static::class, $data);
        }

        if (static::class === self::class && array_key_exists('view', $data) && array_key_exists('data', $data)) {
            return new self($data['view'], $data['data']);
        }

        return parent::resolve($data);
    }

    /**
     * Get the view / view contents that represent the component.
     *
     * @return string
     */
    public function render()
    {
        return $this->view;
    }

    /**
     * Get the data that should be supplied to the view.
     *
     * @return array
     */
    public function data()
    {
        $this->attributes = $this->attributes ?: $this->newAttributeBag();

        $parentAttributes = ($this->data['attributes'] ?? null)?->getAttributes();
        $ownAttributes = $this->attributes->getAttributes();

        if (! $parentAttributes && $ownAttributes === []) {
            $data = $this->data;
            $data['attributes'] = $this->attributes;

            return $data;
        }

        if (! $parentAttributes) {
            return array_merge(
                $ownAttributes,
                $this->data,
                ['attributes' => $this->attributes]
            );
        }

        return array_merge(
            $parentAttributes,
            $ownAttributes,
            $this->data,
            ['attributes' => $this->attributes]
        );
    }
}
