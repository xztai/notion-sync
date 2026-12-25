---
name: База знаний
description: Каталог опубликованных статей и настройки источников.
colors:
  forest: "#204036"
  accent: "#286044"
  accent-hover: "#19452f"
  search-action: "#dfedbc"
  search-action-hover: "#cfdf9e"
  search-action-active: "#c1d58c"
  canvas: "#f6f7f3"
  sidebar: "#edf1e9"
  sidebar-selected: "#dce8d6"
  surface: "#ffffff"
  surface-hover: "#f2f6ee"
  tint: "#e7eee1"
  file-tint: "#edf4e9"
  line: "#dce3db"
  field-outline: "#8c9c8d"
  file-outline: "#d5e0d1"
  notice-outline: "#d4e0ce"
  ink: "#1c2922"
  muted: "#516157"
  pale-ink: "#e1ebe0"
  danger: "#9d2a2c"
  warning: "#8a641c"
  success: "#2a774d"
typography:
  catalogue-title:
    fontFamily: "Golos Text, system-ui, sans-serif"
    fontSize: "3.25rem"
    fontWeight: 650
    lineHeight: 1.16
    letterSpacing: "-.035em"
  page-title:
    fontFamily: "Golos Text, system-ui, sans-serif"
    fontSize: "2.625rem"
    fontWeight: 650
    lineHeight: 1.16
  body:
    fontFamily: "Golos Text, system-ui, sans-serif"
    fontSize: "1rem"
    fontWeight: 400
    lineHeight: 1.55
  mobile-catalogue-title:
    fontSize: "2.1875rem"
  mobile-page-title:
    fontSize: "2rem"
  article-content-title:
    fontSize: "1.5rem"
  catalogue-section-title:
    fontSize: "1.375rem"
  section-title:
    fontSize: "1.25rem"
  article-list-title:
    fontSize: "1.125rem"
  reading-text:
    fontSize: "1.0625rem"
  excerpt:
    fontSize: ".9375rem"
  label:
    fontSize: ".875rem"
  metadata:
    fontSize: ".75rem"
rounded:
  inline-code: ".25rem"
  source: ".375rem"
  control: ".5rem"
  small-icon-tile: ".625rem"
  icon-tile: ".65rem"
  panel: ".875rem"
  search: "1.125rem"
components:
  primary-button:
    backgroundColor: "{colors.accent}"
    textColor: "{colors.surface}"
    rounded: "{rounded.control}"
    padding: ".625rem 1rem"
  search-button:
    backgroundColor: "{colors.search-action}"
    textColor: "{colors.forest}"
    rounded: "{rounded.control}"
    padding: ".625rem 1rem"
  panel:
    backgroundColor: "{colors.surface}"
    rounded: "{rounded.panel}"
    padding: "1.5rem"
---

## Overview

Поиск занимает верхнюю часть каталога. Статьи идут списком, источники доступны в навигации и рядом с каталогом. Подключения ведут от подготовки источника до проверки результата импорта. Статья открывается в колонке для чтения с возвратом к исходной выдаче.

## Colors

Тёмно-зелёная поверхность выделяет поиск. Светло-зелёная кнопка работает на этом фоне, основное действие в белой панели использует более тёмный зелёный. Состояние импорта видно по тексту и цветному индикатору.

## Typography

Локальный Golos Text используется в интерфейсе и статьях. На странице чтения увеличены размер основного текста и межстрочный интервал.

## Layout

Навигация по разделам расположена слева на широком экране и сверху при ширине до 50rem. Каталог переходит в одну колонку при ширине до 64rem. Шаги подключения расположены в одной колонке на всех экранах. Длина строки текста статьи ограничена 70ch.

## Elevation & Depth

Белые поверхности обозначены тонкой рамкой. Соседние строки разделены горизонтальной линией.

## Shapes

Элементы управления имеют скругление .5rem, панели .875rem. Иллюстрация из контуров страниц появляется в блоке поиска при ширине от 37rem.

## Components

- Список статей содержит заголовок, отрывок и название источника. Каждая строка открывает статью.
- Формы используют видимые подписи полей. Ошибки выводятся рядом с полем или действием.
- В диагностике название проверки и состояние расположены в строках. Даты и время показаны в UTC.
