<?php

namespace Database\Seeders;

use App\Models\Article;
use Illuminate\Database\Seeder;
use LogicException;

class DemoArticleSeeder extends Seeder
{
    /** Populate a local catalogue independently of the Notion checkpoint. */
    public function run(): void
    {
        if (! app()->isLocal()) {
            throw new LogicException('Demo articles require APP_ENV=local.');
        }

        $this->article('consultations', 'График консультаций', [
            $this->block('paragraph', 'Групповые консультации проходят в аудитории 204. Для разбора своего проекта запишитесь на отдельную встречу.'),
            $this->block('heading', 'Часы приёма'),
            $this->block('bullet', 'Вторник, 15:00–16:30 — вопросы по курсу.'),
            $this->block('bullet', 'Для проектных консультаций отведена среда, 14:00–16:00.'),
            $this->block('paragraph', 'При записи укажите тему проекта и приложите ссылку на репозиторий.'),
        ]);

        $this->article('classroom', 'Подготовка аудитории', [
            $this->block('paragraph', 'За 15 минут до занятия проверьте проектор, откройте презентацию и разложите материалы на столах.'),
            $this->block('heading', 'Оборудование'),
            $this->block('bullet', 'Подключите ноутбук к проектору и выберите вход HDMI.', [
                $this->block('bullet', 'Откройте первый слайд. Проверьте с последнего ряда, видно ли слово «маяк».'),
            ]),
            $this->block('bullet', 'Запустите короткую запись и проверьте громкость.'),
        ]);

        $this->article('draft', 'Черновик расписания', [
            $this->block('paragraph', 'В новой таблице фиолетовый цвет обозначает перенос встречи.'),
        ], published: false);
    }

    private function block(string $type, string $text, array $children = []): array
    {
        return compact('type', 'text', 'children');
    }

    private function article(string $id, string $title, array $blocks, bool $published = true): void
    {
        $text = [];
        array_walk_recursive($blocks, function (string $value, string $key) use (&$text) {
            if ($key === 'text') {
                $text[] = $value;
            }
        });

        Article::updateOrCreate(
            ['source' => 'demo', 'external_id' => $id],
            [
                'title' => $title,
                'blocks' => $blocks,
                'body_text' => implode("\n", $text),
                'published' => $published,
                'revision' => 'demo-v1',
            ],
        );
    }
}
