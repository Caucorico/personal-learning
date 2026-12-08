<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use DomainException;

final class Curriculum implements \Atelier\Port\Program
{
    private ?array $source = null;

    public function __construct(private string $file) {}

    private function source(): array
    {
        return $this->source ??= json_decode(file_get_contents($this->file),true,512,JSON_THROW_ON_ERROR);
    }

    public function modules(): array
    {
        $modules = [];
        foreach ($this->source()['semaines'] as $week) {
            $lessons = [];
            foreach ($week['jours'] as $day) {
                $lessons[] = ['id'=>sprintf('L%03d',$day['jour']),'title'=>$day['titre'],'kind'=>$day['type']];
            }
            $modules[] = ['title'=>$week['theme'],'milestone'=>$week['jalon'],'lessons'=>$lessons];
        }
        return $modules;
    }

    public function lesson(string $id): array
    {
        foreach ($this->source()['semaines'] as $week) {
            foreach ($week['jours'] as $day) {
                if (sprintf('L%03d',$day['jour']) === $id) {
                    return ['id'=>$id,'module'=>$week['theme'],'milestone'=>$week['jalon'],'source'=>$day,
                        'constraints'=>$this->source()['hypotheses_et_decisions']];
                }
            }
        }
        throw new DomainException('Leçon inconnue.');
    }
}
