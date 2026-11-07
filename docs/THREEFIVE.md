# ThreeFive (3T5F) — вимоги

Статус: 🟡 Чернетка, 2026-11-07. Тільки документація, код не змінювався.

## Мета
Планування від цілі до звіту в 4wp-planner. Ціль — бізнес-результат (відвідувачі, позиції), а не технічна активність.

## Діаграма взаємозв'язків

```mermaid
flowchart LR
  subgraph SRC["Джерела (source)"]
    CORE["core<br/>WP: пости/сторінки<br/>створено, оновлено"]
    SOC["plugin: 4wp-social<br/>репости, фейли, платформи<br/>forwp_social_calendar_events"]
    OTH["plugin: SEO / аналітика<br/>(майбутнє)"]
    MAN["manual<br/>відвідувачі, позиції,<br/>охоплення, аудиторія"]
  end

  REG["Реєстр метрик<br/>forwp_planner_metrics<br/>id, kind, source, provider, unit, aggregation"]

  CORE --> REG
  SOC --> REG
  OTH --> REG
  MAN --> REG
  MAN -. "з'явилась інтеграція" .-> OTH

  REG --> ACT["activity<br/>технічні показники"]
  REG --> OUT["outcome<br/>бізнес-результат"]

  subgraph PER["Періоди (Plan)"]
    GOAL["Ціль<br/>1–2 місяці"]
    SPR["Етапи<br/>1–2 тижні"]
    GOAL -->|"parent_plan_id,<br/>повне покриття"| SPR
  end

  subgraph TT["3T"]
    T1["T1 Target"]
    T2["T2 Top Record"]
    T3["T3 Top-3 Highlights"]
  end

  subgraph FF["5F"]
    F1["F1 Fact"]
    F2["F2 Fact QA = F1/T1"]
    F3["F3 Forecast"]
    F4["F4 Forecast QA = F3/T1"]
    F5["F5 Funnel"]
  end

  OUT -->|"ціль тільки на outcome"| T1
  GOAL --> T1
  SPR --> T1
  GOAL --> T3
  OUT --> F1
  F1 --> F2
  T1 --> F2
  F1 --> F3
  F3 --> F4
  T1 --> F4
  F1 -->|"закриті періоди"| T2
  ACT --> F5
  F5 -->|"веде до"| OUT

  RPT["Звіт<br/>REST /plans/{id}/report"]
  T1 & T2 & T3 & F1 & F2 & F3 & F4 & F5 --> RPT
```

## 1. Модель метрик
Кожна метрика (і кожна ціль) класифікується і прив'язується до джерела та типу збору.

### Тип (kind)
| Тип | Що це | Приклади | Роль у 3T5F |
|---|---|---|---|
| `outcome` — результат | Бізнес-показник, заради якого працюємо | Відвідувачі сайту, позиції, охоплення, ріст аудиторії в мережі | T1 ставиться **тільки** на outcome |
| `activity` — активність | Технічний показник виконання | Опубліковано/оновлено постів і сторінок, репости відео/сторінок, фейли репостів | F5 (воронка), не ціль |

### Джерело (source)
| Джерело | Збір | Приклади |
|---|---|---|
| `core` | Авто, WP core | Опубліковані / оновлені пости й сторінки за період (`post_date`, `post_modified`) |
| `plugin` | Авто, плагін реєструє метрику | 4wp-social: репости, фейли, по платформах (`forwp_social_calendar_events`); далі — SEO, аналітика |
| `manual` | Руками за період | Відвідувачі, охоплення, ріст аудиторії, зміна позицій — поки немає інтеграцій |

Правило: метрика з `manual` переходить на `plugin`, коли з'являється інтеграція. Ціль і історія лишаються ті самі — змінюється тільки джерело.

### Реєстр метрик
- Planner має реєстр: `id`, `label`, `kind`, `source`, `provider` (core / slug плагіна / manual), `unit`, `aggregation` (sum / last / avg).
- Плагіни додають свої метрики через фільтр (напр. `forwp_planner_metrics`). Social від Planner не залежить (ADR 0003 у Social).
- Для `manual` — форма введення значення за період (етап / ціль).

## 2. Періоди
### Основна ціль (Goal)
- Довільний період, 1–2 місяці (`start_date` → `end_date`).
- Одна або кілька outcome-метрик з target.

### Етапи (Sprint) всередині цілі
- 1 або 2 тижні, повністю в межах основної цілі.
- Власний target (частина target цілі).

### Повне покриття календаря
- Етапи поспіль заповнюють ціль без прогалин і перетинів.
- Цілі поспіль заповнюють календар (рік/квартал) без прогалин.

## 3. 3T5F — відповідність
| Код | Назва | Що в Planner | Тип метрики |
|---|---|---|---|
| T1 | Target — ціль | Target на outcome-метриці для цілі й етапу | outcome |
| T2 | Top Record — рекорд | Максимум F1 серед закритих періодів того ж типу й метрики | outcome |
| T3 | Top-3 Highlights | Поле `highlights` на Plan: до 3 пунктів (текст або Item ID) | — |
| F1 | Fact — факт | Значення outcome-метрики за період (core / plugin / manual) | outcome |
| F2 | Fact Quota Attainment | F1 / T1 × 100% | outcome |
| F3 | Forecast — прогноз | Відкрите питання: темп (F1 / днів минуло × днів усього) чи ручний прогноз | outcome |
| F4 | Forecast Quota Attainment | F3 / T1 × 100% | outcome |
| F5 | Funnel — воронка | Activity-метрики, що ведуть до результату: опубліковано/оновлено → репости → (охоплення) → відвідувачі | activity → outcome |

### Приклад: календар 4wp-social, листопад 2026 (знімок 07.11)
- 36 Published, 17 Scheduled, 5 Waiting, 8 Failed — це **activity** (джерело `plugin`: 4wp-social) → F5.
- Ціль (T1) — напр. відвідувачі за місяць → **outcome**, джерело `manual` до появи інтеграції зі статистикою.

## 4. Що є зараз у коді (0.2.0)
| Є | Немає |
|---|---|
| Plan з `start_date` / `end_date` | Довільного періоду: лише weekly / monthly / quarterly |
| Item → Plan | Ієрархії Plan → Plan (ціль → етап) |
| Insights: overdue, gaps, overload | Перевірки покриття календаря |
| Item status (idea → done) | Метрик, target, факту на рівні Plan |
| — | Реєстру метрик і інтеграції з 4wp-social |

## 5. Мінімальні зміни (пропозиція)
1. Plan: `period` + `biweekly`, `bimonthly`, `custom`; `parent_plan_id`; `highlights`.
2. Реєстр метрик (`kind`, `source`, `provider`) + фільтр `forwp_planner_metrics`.
3. Провайдери з коробки: `core` (пости/сторінки створено/оновлено), `plugin:4wp-social` (через `forwp_social_calendar_events`).
4. Plan ↔ метрика: `target` per metric; ручні значення для `manual`.
5. Insights: `coverage_gap`, `coverage_overlap`, `out_of_parent`.
6. REST `fwpp/v1/plans/{id}/report` — T1–T3, F1–F5.
