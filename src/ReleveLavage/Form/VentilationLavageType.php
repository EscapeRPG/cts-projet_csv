<?php

namespace App\ReleveLavage\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;

final class VentilationLavageType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach (['cb' => 'CB', 'especes' => 'Espèces', 'cheque' => 'Chèques', 'bl' => 'BL'] as $field => $label) {
            $builder->add($field, NumberType::class, [
                'label' => $label,
                'required' => false,
                'input' => 'string',
                'scale' => 2,
                'empty_data' => '0',
            ]);
        }

        $builder->add('jetons', IntegerType::class, ['required' => false, 'empty_data' => '0']);
    }
}
