# Схема роботи

Статус: чернетка на погодження. Приклад: курс [WooCommerce](https://4wp.dev/courses/woocommerce-development/).
Синтаксис: https://mermaid.js.org/syntax/swimlanes.html (`swimlane-beta`, Mermaid 11.16+).

![Схема роботи](workflow.png)

Пунктир — TODO.

## Як знаходимо матеріали

| Матеріал | Ознака | WooCommerce зараз |
|---|---|---|
| Курс | обирає автор | 1 |
| Модулі, уроки | ID курсу | 10 і 30 |
| Відео | посилання на курс у тексті | 6 |
| Стаття | посилання на курс або спільна означка | 1, лише за означкою |
| Сторінка | посилання на курс або вручну | 1: `who-are-you-wordpress-developer-in-2027`, посилання в шаблоні |

Знайдене — кандидати. Склад діаграми підтверджує автор.

## Джерело схеми

```mermaid
swimlane-beta LR
  accTitle: Як працює Swimlane у 4WP Planner
  accDescr: Автор обирає курс, Planner знаходить кандидатів, автор підтверджує склад, далі перевіряються платформи та SEO, і Planner показує стан.
  subgraph author [Автор]
    start([Нова діаграма])
    pick[Обрати курс<br/>WooCommerce]
    check{Належить<br/>до курсу?}
    view([Видно стан<br/>і прогалини])
  end
  subgraph planner [4WP Planner]
    find[Знайти<br/>кандидатів]
    drop[Прибрати]
    draw[Зібрати<br/>swimlane]
  end
  subgraph site [Сайт: джерело]
    mats[Курс, відео,<br/>статті, сторінки]
  end
  subgraph platforms [Платформи]
    pub{Опубліковано?}
    yes[Дата<br/>і посилання]
    no[Прогалина]
  end
  subgraph seo [SEO]
    sent[Відправлено<br/>на індекс]
    agent[Зайшов агент:<br/>логи сервера<br/>TODO]
    keys[Focus keywords,<br/>позиції]
    stats[Відвідування,<br/>записи на курс]
    links[Беклінки: Ahrefs,<br/>Search Console<br/>TODO]
  end
  start --> pick --> find --> check
  check -->|Ні| drop
  check -->|Так| mats
  mats --> pub
  pub -->|Так| yes
  pub -->|Ні| no
  mats --> sent --> agent --> keys --> stats --> links
  yes --> draw
  no --> draw
  links --> draw
  draw --> view
  classDef a fill:#f5ad45,stroke:#0b0b0b,color:#0b0b0b
  classDef p fill:#b18aff,stroke:#0b0b0b,color:#0b0b0b
  classDef s fill:#f57ff5,stroke:#0b0b0b,color:#0b0b0b
  classDef f fill:#69adff,stroke:#0b0b0b,color:#0b0b0b
  classDef g fill:#5fcb85,stroke:#0b0b0b,color:#0b0b0b
  classDef todo fill:#ffffff,stroke:#0b0b0b,color:#0b0b0b,stroke-dasharray:6 5
  class start,pick,check,view a
  class find,drop,draw p
  class mats s
  class pub,yes,no f
  class sent,keys,stats g
  class agent,links todo
```
