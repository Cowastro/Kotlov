<style>
    /* Keep wide Filament tables inside the content area instead of widening the whole admin layout. */
    .fi-main-ctn,
    .fi-main,
    .fi-page,
    .fi-page-main,
    .fi-page-content,
    .fi-page-content > * {
        min-width: 0;
        max-width: 100%;
    }

    .fi-ta-ctn {
        min-width: 0;
        max-width: 100%;
        /* Filament renders the filters dropdown inside this container. Hiding
           overflow clips the dropdown at the bottom edge of short tables. */
        overflow: visible;
    }

    .fi-ta-content-ctn {
        max-width: 100%;
        overflow-x: auto;
        overscroll-behavior-inline: contain;
    }

    /* Do not crush words and phone numbers into one-character lines in narrow cells. */
    .fi-ta-cell {
        overflow-wrap: break-word;
        word-break: normal;
    }

    /* Desktop is the manager's dense workspace: keep all Filament components
       on the same compact type scale instead of shrinking individual pages.
       Touch targets and the original type scale stay unchanged on phones. */
    @media (min-width: 1024px) {
        .fi-body {
            --text-xs: 0.6875rem;
            --text-xs--line-height: 1rem;
            --text-sm: 0.8125rem;
            --text-sm--line-height: 1.125rem;
            --text-base: 0.9375rem;
            --text-base--line-height: 1.375rem;
            --text-lg: 1.0625rem;
            --text-lg--line-height: 1.5rem;
            --text-xl: 1.125rem;
            --text-xl--line-height: 1.625rem;
            --text-2xl: 1.375rem;
            --text-2xl--line-height: 1.75rem;
            --text-3xl: 1.625rem;
            --text-3xl--line-height: 2rem;
        }

        .fi-sidebar-nav,
        .fi-sidebar-nav-groups {
            row-gap: 1rem;
        }

        .fi-sidebar-nav {
            padding-block: 1rem;
        }

        .fi-sidebar-item-btn,
        .fi-sidebar-group-btn {
            gap: 0.625rem;
            padding-block: 0.375rem;
        }
    }

    /* The order queue is information-dense, so keep its rhythm compact without
       making controls or the rest of the admin panel smaller. */
    .order-queue-nav {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: .5rem;
    }

    .order-queue-nav__more {
        min-width: 13rem;
        margin-inline-start: auto;
    }

    .order-deal {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        row-gap: .3rem;
        width: 100%;
        min-width: 0;
        color: var(--gray-700);
        text-align: start;
        white-space: normal;
        overflow-wrap: break-word;
    }

    .dark .order-deal {
        color: var(--gray-200);
    }

    .order-deal--compact {
        padding: .4rem .375rem;
        min-width: 0;
        font-size: .8125rem;
        line-height: 1.25rem;
    }

    .orders-workspace .fi-ta-cell-deal-progress,
    .orders-workspace .fi-ta-header-cell-deal-progress {
        width: 24rem;
        min-width: 24rem;
    }

    .orders-workspace--attention :is(.fi-ta-cell-deal-progress, .fi-ta-header-cell-deal-progress) {
        width: 13rem;
        min-width: 13rem;
    }

    [data-order-queue-attention] {
        max-width: 18rem;
        white-space: normal;
        overflow-wrap: anywhere;
    }

    .order-deal > * {
        min-width: 0;
    }

    /* Every order uses the same six-stage ruler, including archived orders. */
    .order-deal > * + * {
        margin-top: 6px;
    }

    [id^="order-item-"]:target {
        border-radius: 0.375rem;
        outline: 2px solid var(--primary-500, #d97706);
        outline-offset: 4px;
    }

    .order-deal--compact > .order-deal__heading,
    .order-deal--compact > .order-deal__track,
    .order-deal--compact > .order-deal__control,
    .order-deal--compact > .order-deal__facts {
        width: 100%;
        box-sizing: border-box;
    }

    .order-deal__heading > strong {
        font-size: .875rem;
        line-height: 1.25rem;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .order-deal__heading,
    .order-deal__control {
        display: flex;
        justify-content: space-between;
        align-items: baseline;
        gap: .5rem;
    }

    .order-deal__heading > span {
        font-size: .75rem;
        opacity: .65;
        white-space: nowrap;
    }

    .order-finshop-badge {
        min-width: 0;
        margin-inline-end: auto;
    }

    .order-finshop-action {
        font-size: .75rem;
        text-decoration: underline;
        text-underline-offset: .15em;
    }

    .order-deal__track {
        display: grid;
        grid-template-columns: repeat(6, minmax(0, 1fr));
        gap: .25rem;
        align-items: start;
    }

    .order-deal__step {
        min-width: 0;
        width: 100%;
        min-height: 34px;
        cursor: pointer;
        text-align: center;
    }

    .order-deal__step:disabled {
        cursor: default;
    }

    .order-deal__step:focus-visible {
        outline: 2px solid #f59e0b;
        outline-offset: 2px;
        border-radius: .25rem;
    }

    .order-deal__bar {
        display: block;
        height: 6px;
        border-radius: 4px;
        background: var(--gray-200);
    }

    .dark .order-deal__bar {
        background: var(--gray-700);
    }

    .order-deal__step.is-done .order-deal__bar {
        background: #22c55e;
    }

    .order-deal__step.is-current .order-deal__bar {
        background: #f59e0b;
        box-shadow: 0 0 0 2px rgb(245 158 11 / .18);
    }

    .order-deal__step:not(:disabled):hover .order-deal__bar {
        background: #fbbf24;
    }

    .order-deal__step-label {
        display: block;
        margin-top: .5rem;
        font-size: .8125rem;
    }

    .order-deal--compact .order-deal__step-label {
        display: block;
        margin-top: .25rem;
        font-size: .75rem;
        line-height: 1rem;
        white-space: nowrap;
        max-width: 100%;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .order-deal__control {
        font-size: .8125rem;
        color: var(--gray-500);
    }

    .order-deal__control > span {
        flex: 1;
        min-width: 0;
        white-space: normal;
        overflow-wrap: break-word;
    }

    .order-deal__control > button {
        color: #b45309;
        text-decoration: underline;
        cursor: pointer;
        flex-shrink: 0;
        white-space: nowrap;
    }

    .dark .order-deal__control > button {
        color: #fbbf24;
    }

    .order-deal__control.is-today {
        color: #b45309;
    }

    .dark .order-deal__control.is-today {
        color: #fbbf24;
    }

    .order-deal__control.is-overdue {
        color: #dc2626;
        font-weight: 600;
    }

    .dark .order-deal__control.is-overdue {
        color: #f87171;
    }

    .order-deal__next {
        margin-top: .25rem;
        overflow-wrap: anywhere;
    }

    .order-deal--full .order-deal__next {
        margin-block: .75rem;
        padding: .75rem 1rem;
        border-inline-start: 3px solid #f59e0b;
        border-radius: .5rem;
        background: rgb(245 158 11 / .08);
        font-size: .875rem;
        line-height: 1.35;
    }

    .order-deal--full .order-deal__next > p {
        margin-top: .25rem;
    }

    .order-deal__step-label--short {
        display: none;
    }

    @media (max-width: 640px) {
        .order-deal__step-label--long {
            display: none;
        }

        .order-deal__step-label--short {
            display: block;
            font-size: .6875rem;
            line-height: 1.15;
            overflow-wrap: anywhere;
        }
    }

    .order-deal--compact .order-deal__next {
        display: -webkit-box;
        -webkit-box-orient: vertical;
        -webkit-line-clamp: 1;
        overflow: hidden;
    }

    .order-deal__facts {
        display: flex;
        flex-wrap: wrap;
        column-gap: .6rem;
        row-gap: .1rem;
        margin-top: .25rem;
        font-size: .75rem;
        opacity: .8;
    }

    .order-deal--compact .order-deal__fulfillment-status {
        display: none;
    }

    .order-deal--compact .order-deal__facts > span:first-child {
        flex-basis: 100%;
    }

    .order-deal__changed {
        margin-top: .5rem;
        color: var(--gray-500);
        font-size: .75rem;
    }

    @media (max-width: 640px) {
        .order-deal--full .order-deal__step-label {
            font-size: .75rem;
            overflow-wrap: anywhere;
        }
    }

    .orders-workspace .fi-ta-header-cell {
        padding: .5rem .375rem;
    }

    .orders-workspace .fi-ta-text:not(.fi-inline),
    .orders-workspace .fi-ta-icon {
        padding: .4rem .375rem;
    }

    .orders-workspace .fi-ta-actions {
        gap: 0.25rem;
        white-space: nowrap;
    }

    .orders-workspace .fi-ta-actions .fi-btn {
        padding-inline: 0.55rem;
    }

    .orders-workspace .fi-ta-header-toolbar .fi-ta-search-field {
        width: min(24rem, 62vw);
    }

    .orders-workspace .order-cell-line {
        display: block;
        max-width: 9rem;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .orders-workspace .order-cell-details {
        max-width: 100%;
        text-align: start;
    }

    .orders-workspace .order-onec-line {
        display: block;
        width: max-content;
        max-width: 6.75rem;
        white-space: normal;
        line-height: 1.15;
        overflow-wrap: anywhere;
    }

    .orders-workspace .order-cell-details > summary {
        cursor: pointer;
        line-height: 1.1rem;
        color: inherit;
    }

    .orders-workspace .order-cell-details__body {
        margin-top: .375rem;
        padding-inline-start: .375rem;
        overflow-wrap: anywhere;
    }

    .orders-workspace .order-cell-details__body > hr {
        margin-block: .375rem;
        opacity: .2;
    }

    .orders-workspace .fi-ta-cell-items-list {
        min-width: 8rem;
    }

    .orders-workspace .order-item-preview {
        /* Use the space allocated by the table without letting long product names widen it. */
        contain: inline-size;
    }

    .orders-workspace .order-item-preview > summary .order-cell-line {
        display: inline-block;
        max-width: calc(100% - 1.2rem);
        vertical-align: bottom;
    }

    .orders-workspace .order-item-preview__count {
        display: block;
        padding-inline-start: .8rem;
        font-size: .6875rem;
        font-weight: 500;
        opacity: .75;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .orders-workspace .order-summary-status,
    .orders-workspace .order-summary-total {
        display: none;
    }

    .orders-workspace .order-payment-confirmed {
        color: var(--success-600);
        font-weight: 600;
    }

    .orders-workspace .order-control-indicator {
        display: block;
        color: var(--warning-600);
        white-space: nowrap;
    }

    .orders-workspace .fi-ta-cell-customer-name a[href^="tel:"],
    .orders-workspace .fi-ta-cell-economics .order-cell-details > summary {
        white-space: nowrap;
    }

    .dark .orders-workspace .order-payment-confirmed {
        color: var(--success-400);
    }

    .dark .orders-workspace .order-control-indicator {
        color: var(--warning-400);
    }

    .orders-workspace .fi-ta-content-ctn {
        container-type: inline-size;
        /* Match Floating UI's container-query offset parent for fixed menus. */
        contain: layout;
    }

    @container (width < 64rem) {
        .orders-workspace :is(.fi-ta-header-cell-economics, .fi-ta-cell-economics) {
            display: none;
        }

        .orders-workspace .order-summary-total {
            display: block;
            font-weight: 600;
        }
    }

    @container (min-width: 80rem) {
        .orders-workspace .fi-ta-header-cell-number {
            min-width: 9rem;
        }

        .orders-workspace .fi-ta-header-cell-customer-name {
            min-width: 12rem;
        }

        .orders-workspace .fi-ta-header-cell-economics {
            min-width: 11rem;
        }

        .orders-workspace .fi-ta-header-cell-status {
            min-width: 10rem;
        }

        .orders-workspace .fi-ta-header-cell-responsible {
            min-width: 8.5rem;
        }

        .orders-workspace .fi-ta-cell-customer-name .order-cell-line {
            max-width: 100%;
        }

        .orders-workspace .fi-ta-cell-economics .fi-ta-text-item {
            white-space: nowrap;
        }

        .orders-workspace .order-item-preview > summary .order-cell-line {
            display: -webkit-inline-box;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 2;
            white-space: normal;
            overflow-wrap: anywhere;
            vertical-align: top;
        }
    }

    @media (max-width: 1279px) {
        .orders-workspace .order-summary-total {
            display: block;
            font-weight: 600;
        }
    }

    @media (max-width: 767px) {
        .order-queue-nav__more {
            width: 100%;
        }

        .orders-workspace .order-summary-status {
            display: block;
            max-width: 8rem;
        }

        .orders-workspace .fi-ta-actions {
            gap: 0;
        }
    }

    .orders-workspace .fi-ta-cell-responsible .fi-ta-text-item-label,
    .orders-workspace .fi-ta-cell-management-attention .fi-ta-text-item-label {
        line-height: 1.1rem;
    }

    .orders-workspace .fi-ta-cell-onec-sync-state,
    .orders-workspace .fi-ta-header-cell-onec-sync-state {
        min-width: 3.5rem;
        white-space: nowrap;
    }

    /* Product management must stay scan-friendly even with long supplier data. */
    .products-workspace .fi-ta-header-cell {
        padding: 0.5rem 0.375rem;
    }

    .products-workspace .fi-ta-text:not(.fi-inline),
    .products-workspace .fi-ta-icon,
    .products-workspace .fi-ta-image {
        padding: 0.375rem 0.25rem;
    }

    /* Allow long codes, badges and descriptions to wrap within the available
       space before the table starts scrolling. Keep action icons together. */
    .products-workspace .fi-ta-cell,
    .products-workspace .fi-ta-header-cell {
        white-space: normal;
    }

    .products-workspace .fi-ta-text-item,
    .products-workspace .fi-ta-text-description,
    .products-workspace .fi-ta-cell .fi-badge {
        white-space: normal;
        overflow-wrap: anywhere;
    }

    .products-workspace .fi-ta-cell-suppliers-list .fi-ta-text-description,
    .products-workspace .fi-ta-cell-operational-status .fi-ta-text-description {
        white-space: normal;
        overflow-wrap: anywhere;
        line-height: 1.15rem;
        max-width: 100%;
    }

    .products-workspace .products-supplier-contacts {
        display: grid;
        gap: .5rem;
        width: 100%;
        min-width: 0;
        white-space: normal;
        overflow-wrap: anywhere;
    }

    .products-workspace .products-supplier-contact,
    .products-workspace .products-supplier-contact-name {
        display: block;
        min-width: 0;
        max-width: 100%;
    }

    .products-workspace .products-supplier-contact-links {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: .375rem;
        min-width: 0;
        max-width: 100%;
    }

    .products-workspace .products-supplier-contact-links > span {
        min-width: 0;
        max-width: 100%;
    }

    .products-workspace .products-supplier-contact-links a[href^="tel:"] {
        white-space: nowrap;
    }

    .products-workspace .fi-ta-cell-operational-status,
    .products-workspace .fi-ta-header-cell-operational-status {
        width: 9rem;
    }

    .products-workspace {
        container: product-list / inline-size;
    }

    .product-list-return-link {
        display: none;
    }

    @media (width < 640px) {
        .product-list-return-link {
            display: inline-flex;
            align-items: center;
            min-height: 2rem;
            color: var(--primary-600);
            font-size: .8125rem;
        }

        .dark .product-list-return-link {
            color: var(--primary-400);
        }

        .fi-layout:has(.products-workspace) .fi-topbar-end > nav[aria-label="Рабочий режим"] {
            display: none !important;
        }

        .fi-layout:has(.products-workspace) .fi-topbar-end {
            gap: .5rem;
            min-width: 0;
        }

        .fi-resource-products.fi-resource-list-records-page .fi-page-header-main-ctn {
            gap: .625rem;
            padding-block: .625rem;
        }

        .fi-resource-products.fi-resource-list-records-page .fi-header {
            flex-direction: row;
            flex-wrap: wrap;
            align-items: center;
            gap: .375rem .625rem;
        }

        .fi-resource-products.fi-resource-list-records-page .fi-header-heading {
            font-size: 1.125rem;
            line-height: 1.5rem;
        }

        .fi-resource-products.fi-resource-list-records-page .fi-header-actions-ctn .fi-btn {
            font-size: .75rem;
            padding: .375rem .5rem;
        }

        .fi-resource-products.fi-resource-list-records-page .fi-page-header-main-ctn > .fi-sc {
            gap: .5rem;
        }

        .fi-resource-products.fi-resource-list-records-page .fi-tabs {
            padding: .25rem;
        }

        .fi-resource-products.fi-resource-list-records-page .fi-tabs-item {
            padding: .375rem .5rem;
            white-space: nowrap;
        }

        .products-workspace .fi-ta-ctn {
            overflow: visible;
        }

        .products-workspace .fi-ta-header-ctn {
            position: sticky;
            top: var(--topbar-height, 4rem);
            z-index: 20;
            border-radius: .75rem .75rem 0 0;
            background-color: white;
        }

        .dark .products-workspace .fi-ta-header-ctn {
            background-color: var(--gray-900);
        }

        .products-workspace .fi-ta-filters-dropdown > .fi-dropdown-panel {
            max-height: 60dvh;
            overflow-y: auto;
            overscroll-behavior-y: contain;
        }

        .products-workspace .fi-ta-header-toolbar {
            gap: .25rem;
            padding: .5rem;
        }

        .products-workspace .fi-ta-header-toolbar > .fi-ta-actions:not(:has(> :not([style*="display: none"]))) {
            display: none;
        }

        .products-workspace .fi-ta-header-toolbar > :has(.fi-ta-search-field) {
            flex: 1 1 100%;
            gap: .375rem;
            min-width: 0;
        }

        .products-workspace .fi-ta-search-field {
            flex: 1;
            min-width: 0;
        }

        .products-workspace .fi-ta-search-field input {
            font-size: 16px;
        }

        .products-workspace .fi-ta-table-stacked-header-cell {
            padding: .25rem .5rem;
        }

        .products-workspace .fi-ta-table.fi-ta-table-stacked-on-mobile > tbody > .fi-ta-row {
            display: grid;
            grid-template-columns: 2.25rem minmax(0, 1fr) minmax(0, 1fr) 2rem;
            grid-template-areas:
                "select name name name"
                "photo sku code actions"
                "photo price status actions";
            align-items: center;
            gap: .125rem .375rem;
            padding: .25rem .5rem;
        }

        .products-workspace .fi-ta-table.fi-ta-table-stacked-on-mobile > tbody > .fi-ta-row > .fi-ta-cell {
            display: none;
            min-width: 0;
            width: auto !important;
            padding: 0;
        }

        .products-workspace .fi-ta-table.fi-ta-table-stacked-on-mobile > tbody > .fi-ta-row > :is(
            .fi-ta-cell-images, .fi-ta-cell-name, .fi-ta-cell-sku, .fi-ta-cell-onec-link, .fi-ta-cell-price,
            .fi-ta-cell-operational-status, .fi-ta-selection-cell, .fi-ta-cell:has(> .fi-ta-actions)
        ) {
            display: block;
        }

        .products-workspace .fi-ta-row .fi-ta-cell-images { grid-area: photo; }
        .products-workspace .fi-ta-row .fi-ta-cell-name { grid-area: name; }
        .products-workspace .fi-ta-row .fi-ta-cell-sku { grid-area: sku; }
        .products-workspace .fi-ta-row .fi-ta-cell-onec-link { grid-area: code; }
        .products-workspace .fi-ta-row .fi-ta-cell-price { grid-area: price; }
        .products-workspace .fi-ta-row .fi-ta-cell-operational-status { grid-area: status; }

        .products-workspace .fi-ta-row > .fi-ta-selection-cell {
            grid-area: select;
            position: static;
            justify-self: center;
        }

        .products-workspace .fi-ta-row > .fi-ta-cell:has(> .fi-ta-actions) {
            grid-area: actions;
        }

        .products-workspace .fi-ta-row .fi-ta-actions {
            justify-content: center;
        }

        .products-workspace .fi-ta-row .fi-ta-actions > :not(.fi-dropdown) {
            display: none;
        }

        .products-workspace .fi-ta-row .fi-ta-cell-label,
        .products-workspace .fi-ta-row .fi-ta-text-description {
            display: none;
        }

        .products-workspace .fi-ta-row .fi-ta-text,
        .products-workspace .fi-ta-row .fi-ta-icon,
        .products-workspace .fi-ta-row .fi-ta-image {
            min-width: 0;
            padding: 0;
        }

        .products-workspace .fi-ta-row .fi-ta-image img {
            width: 2.25rem !important;
            height: 2.25rem !important;
            object-fit: contain;
        }

        .products-workspace .fi-ta-row .fi-ta-text-item {
            font-size: .75rem;
            line-height: 1rem;
        }

        .products-workspace .fi-ta-row .fi-ta-cell-sku .fi-ta-text-item {
            display: block;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .products-workspace .fi-ta-row .fi-badge {
            display: inline-block;
            max-width: 100%;
            overflow: hidden;
            text-overflow: ellipsis;
            vertical-align: middle;
            white-space: nowrap;
            font-size: .6875rem;
            line-height: .875rem;
        }

        .products-workspace .fi-ta-row .fi-ta-text-has-descriptions {
            gap: 0;
        }

        .products-workspace .fi-ta-row .fi-ta-cell-name .fi-ta-text-item {
            display: -webkit-box;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 2;
            overflow: hidden;
            font-size: .8125rem;
            line-height: 1.05rem;
        }
    }

    /* On laptops the sidebar can leave less room than a full table row.
       Use the same labelled cells, with sorting and bulk selection above. */
    @media (min-width: 640px) {
        @container product-list (max-width: 80rem) {
            .products-workspace .fi-ta-table,
            .products-workspace .fi-ta-table > thead,
            .products-workspace .fi-ta-table > tbody {
                display: block;
            }

            .products-workspace .fi-ta-table > thead > tr:not(.fi-ta-table-stacked-header-row) {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
            }

            .products-workspace .fi-ta-table > thead th:not(.fi-ta-selection-cell):not([aria-sort]) {
                display: none;
            }

            .products-workspace .fi-ta-table > thead th[aria-sort] {
                width: auto !important;
            }

            .products-workspace .fi-ta-record {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(min(9rem, 100%), 1fr));
                gap: .25rem .5rem;
                padding: .5rem;
            }

            .products-workspace .fi-ta-record > .fi-ta-cell {
                width: auto;
                min-width: 0;
                padding: 0;
            }

            .products-workspace .fi-ta-record .fi-ta-cell-label {
                display: block;
                font-size: .6875rem;
                color: var(--gray-500);
            }

            .products-workspace .fi-ta-record .fi-ta-actions {
                flex-wrap: wrap;
            }
        }
    }

    .fi-resource-contact-requests.fi-resource-list-records-page .fi-ta-header-cell {
        padding-block: .5rem;
    }

    .fi-resource-contact-requests.fi-resource-list-records-page .fi-ta-text:not(.fi-inline) {
        padding-block: .4rem;
    }

    .fi-resource-contact-requests.fi-resource-list-records-page .fi-ta-selection-cell,
    .fi-resource-contact-requests.fi-resource-list-records-page .fi-ta-cell:has(> .fi-ta-actions) {
        padding-block: .375rem;
    }

    .fi-resource-contact-requests.fi-resource-list-records-page .fi-ta-cell-message {
        max-width: min(34rem, 38vw);
    }

    .fi-resource-contact-requests.fi-resource-list-records-page .contact-request-needs-attention {
        box-shadow: inset 3px 0 #f59e0b;
    }

    /* CRM shares one bounded workspace: long values may wrap inside their
       component, never change the width of the page, dialog, or neighbouring column. */
    :is(.fi-resource-crm-mail-threads, .fi-resource-crm-counterparties, .fi-resource-crm-contacts)
        :is(.fi-sc, .fi-sc-component, .fi-in-entry, .fi-section-content, .fi-header-actions-ctn) {
        min-width: 0;
        max-width: 100%;
    }

    :is(.fi-resource-crm-mail-threads, .fi-resource-crm-counterparties, .fi-resource-crm-contacts)
        :is(.fi-in-text-item-label, .fi-section-heading) {
        overflow-wrap: anywhere;
    }

    :is(.fi-resource-crm-mail-threads, .fi-resource-crm-counterparties, .fi-resource-crm-contacts) .fi-header-heading {
        display: -webkit-box;
        -webkit-box-orient: vertical;
        -webkit-line-clamp: 2;
        overflow: hidden;
        overflow-wrap: anywhere;
    }

    .crm-mail-thread-page .fi-header-actions-ctn .fi-ac {
        flex-wrap: wrap;
        min-width: 0;
        max-width: 100%;
    }

    .crm-mail-thread-page .fi-header-actions-ctn .fi-btn {
        min-width: 0;
        white-space: normal;
    }

    .crm-mail-list-page .crm-mail-subject-cell { min-width: 16rem; }
    .crm-mail-list-page .crm-mail-sender-cell .fi-ta-text { max-width: 13rem; }
    .crm-mail-list-page .crm-mail-client-cell .fi-ta-text { max-width: 12rem; }
    .crm-mail-list-page .crm-mail-owner-cell .fi-ta-text { max-width: 10rem; }

    .crm-mail-list-page :is(.crm-mail-sender-cell, .crm-mail-client-cell, .crm-mail-owner-cell)
        :is(.fi-ta-text-description, .fi-ta-text-item-label) {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .crm-mail-list-page .crm-mail-status-cell .fi-ta-text-description {
        max-width: 8rem;
        white-space: normal;
    }

    /* Secondary facts remain on wide desktops and in each record. On office
       screens reserve room for sender, subject, owner, state, and actions. */
    @media (min-width: 640px) and (max-width: 1919px) {
        .crm-mail-list-page :is(.crm-mail-priority-cell, .crm-mail-stage-cell,
            .fi-ta-header-cell-priority, .fi-ta-header-cell-client-sales-stage) { display: none; }
        .crm-mail-list-page .fi-ta-actions {
            width: 7.5rem;
            max-width: 7.5rem;
            flex-wrap: wrap;
        }
    }

    @media (min-width: 640px) and (max-width: 1599px) {
        .crm-mail-list-page :is(.crm-mail-client-cell, [class~="fi-ta-header-cell-counterparty.name"]) { display: none; }
        .crm-mail-list-page .crm-mail-sender-cell .fi-ta-text { max-width: 11rem; }
        .crm-mail-list-page .crm-mail-owner-cell .fi-ta-text { max-width: 9rem; }
        .crm-mail-list-page .fi-ta-actions { width: 6.5rem; max-width: 6.5rem; }
    }

    @media (max-width: 639px) {
        .crm-mail-list-page :is(.crm-mail-client-cell, .crm-mail-priority-cell, .crm-mail-stage-cell) { display: none; }
        :is(.fi-resource-crm-mail-threads, .fi-resource-crm-counterparties, .fi-resource-crm-contacts) .fi-header-heading { -webkit-line-clamp: 3; }
        .crm-mail-list-page .crm-mail-subject-cell { min-width: 0; }
        .crm-mail-list-page :is(.crm-mail-sender-cell, .crm-mail-client-cell, .crm-mail-owner-cell) .fi-ta-text { max-width: 100%; }
        .crm-mail-list-page :is(.crm-mail-sender-cell, .crm-mail-client-cell, .crm-mail-owner-cell)
            :is(.fi-ta-text-description, .fi-ta-text-item-label) {
            white-space: normal;
            overflow-wrap: anywhere;
        }
        .crm-mail-list-page .fi-ta-actions { max-width: 100%; flex-wrap: wrap; }
        .crm-mail-list-page .fi-ta-actions .fi-icon-btn { width: 2.5rem; height: 2.5rem; }
    }

    /* These application views are outside Filament's precompiled utility CSS.
       Use explicit styles so the same preview works in cards and action dialogs. */
    .crm-assistant-panel,
    .crm-assistant-panel__content,
    .crm-assistant-draft,
    .crm-assistant-draft__content,
    .crm-assistant-preview {
        min-width: 0;
        max-width: 100%;
        overflow-wrap: anywhere;
    }

    .crm-assistant-panel__content > * + *,
    .crm-assistant-preview > * + * { margin-top: .625rem; }
    .crm-assistant-panel__content,
    .crm-assistant-preview { font-size: .8125rem; line-height: 1.5; }

    .crm-assistant-draft {
        border: 1px solid var(--gray-200, #e5e7eb);
        border-radius: .5rem;
    }

    .crm-assistant-draft > summary {
        cursor: pointer;
        padding: .75rem;
    }

    .crm-assistant-draft > summary > span:first-child { font-weight: 600; }
    .crm-assistant-draft > summary > span:last-child {
        margin-inline-start: .5rem;
        color: var(--gray-500, #6b7280);
        font-size: .75rem;
    }

    .crm-assistant-draft__content { padding: 0 .75rem .75rem; }
    .crm-assistant-preview__body {
        max-height: min(24rem, 55vh);
        overflow: auto;
        overscroll-behavior: contain;
        padding: .75rem;
        border: 1px solid var(--gray-200, #e5e7eb);
        border-radius: .5rem;
        background: var(--gray-50, #f9fafb);
        white-space: pre-wrap;
        overflow-wrap: anywhere;
        word-break: normal;
    }

    .crm-assistant-preview__table { max-width: 100%; overflow-x: auto; }
    .crm-assistant-preview__table table { width: 100%; text-align: start; }
    .crm-assistant-preview__table :is(th, td) { padding: .375rem .5rem; vertical-align: top; }

    .dark .crm-assistant-draft,
    .dark .crm-assistant-preview__body { border-color: var(--gray-700, #374151); }
    .dark .crm-assistant-preview__body { background: rgb(255 255 255 / .025); }
    .dark .crm-assistant-draft > summary > span:last-child { color: var(--gray-400, #9ca3af); }

    @media (max-width: 640px) {
        .crm-assistant-draft > summary > span:last-child { display: block; margin-inline-start: 1rem; }
        .crm-assistant-preview__body { padding: .5rem; max-height: 45vh; }
    }

    /* Mail is reviewed on narrower office displays. Keep operational columns
       compact so the table fits without sacrificing sender and subject. */
    .crm-mail-list-page .crm-mail-row-unread > td {
        background-color: #fffbeb;
    }

    .crm-mail-list-page .crm-mail-row-unread:hover > td {
        background-color: #fef3c7;
    }

    .dark .crm-mail-list-page .crm-mail-row-unread > td {
        background-color: #342b1d;
    }

    .dark .crm-mail-list-page .crm-mail-row-unread:hover > td {
        background-color: #403322;
    }

    .crm-mail-list-page .crm-mail-row-unread > td:first-child {
        box-shadow: inset 3px 0 #f59e0b;
    }

    .crm-mail-list-page .crm-mail-unread-label {
        display: inline-flex;
        align-items: center;
        gap: .375rem;
        color: #92400e;
        font-weight: 700;
        white-space: nowrap;
    }

    .dark .crm-mail-list-page .crm-mail-unread-label {
        color: #fcd34d;
    }

    .crm-mail-list-page .crm-mail-unread-label::before {
        content: '';
        width: .375rem;
        height: .375rem;
        border-radius: 50%;
        background-color: #f59e0b;
        flex-shrink: 0;
    }

    @media (min-width: 1024px) {
        .crm-mail-queue__nav {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: .5rem;
        }

        .crm-mail-queue__folders {
            margin-inline-start: auto;
            min-width: 12rem;
        }

        .crm-mail-queue__hint {
            margin-top: .6rem;
            font-size: .8125rem;
            color: var(--gray-600);
        }

        .dark .crm-mail-queue__hint {
            color: var(--gray-400);
        }

        .crm-mail-queue__health {
            margin-top: .6rem;
            font-size: .8125rem;
        }

        .crm-mail-queue__health summary {
            cursor: pointer;
            width: fit-content;
        }

        .crm-mail-queue__health > div {
            margin-top: .75rem;
        }

        .crm-mail-list-page .fi-ta-header-toolbar .fi-ta-search-field {
            width: min(28rem, 62vw);
        }

        @media (max-width: 640px) {
            .crm-mail-queue__folders {
                width: 100%;
            }
        }

        .crm-mail-list-page .fi-ta-header-cell {
            padding: 0.5rem 0.375rem;
            font-size: 0.72rem;
            line-height: 1rem;
        }

        .crm-mail-list-page .fi-ta-text:not(.fi-inline),
        .crm-mail-list-page .fi-ta-icon {
            padding: 0.55rem 0.375rem;
        }

        .crm-mail-list-page .fi-ta-cell .fi-ta-text-item-label {
            font-size: 0.75rem;
            line-height: 1.05rem;
        }

        .crm-mail-list-page .fi-ta-cell .fi-ta-text-item-description {
            font-size: 0.675rem;
            line-height: 0.95rem;
        }

        .crm-mail-list-page .fi-ta-actions {
            gap: 0.125rem;
            padding-inline: 0.25rem;
            white-space: nowrap;
        }

        .crm-mail-list-page .fi-ta-actions .fi-icon-btn {
            width: 1.75rem;
            height: 1.75rem;
            padding: 0.25rem;
        }

        .crm-mail-list-page .fi-ta-actions .fi-icon {
            width: 1rem;
            height: 1rem;
        }
    }

    /* Order view is an operational screen: keep the primary facts dense and
       let explicitly collapsible technical sections carry the long detail. */
    .order-view-page .fi-main {
        padding-top: 1rem;
    }

    .order-view-page .fi-sc {
        gap: 0.75rem;
    }

    .order-view-page .fi-section-header {
        padding: 0.7rem 1rem;
    }

    .order-view-page .fi-section-content {
        padding: 0.8rem 1rem;
    }

    .order-view-page .fi-in-repeatable.fi-contained > .fi-in-repeatable-item {
        padding: 0.8rem;
    }

    .order-view-page .fi-in-entry-wrp {
        gap: 0.2rem;
    }

    @media (max-width: 700px) {
        /* Order actions follow one predictable mobile hierarchy: operational
           steps use full rows, while the two secondary closing actions share
           the final row. */
        .order-view-page .fi-header-actions-ctn {
            width: 100%;
            align-items: stretch;
        }

        .order-view-page .fi-header-actions-ctn > .fi-ac {
            display: grid;
            width: 100%;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }

        .order-view-page .fi-header-actions-ctn .order-view-action {
            width: 100%;
            min-width: 0;
            min-height: 48px;
            justify-content: center;
            padding: 10px 13px;
            border-radius: 12px;
            line-height: 1.2;
            text-align: center;
            white-space: normal;
            box-shadow: 0 1px 2px rgb(15 23 42 / 0.08);
        }

        .order-view-page .fi-header-actions-ctn .order-view-action--primary {
            grid-column: 1 / -1;
        }

        .order-view-page .fi-header-actions-ctn .order-view-action > .fi-icon {
            width: 20px;
            height: 20px;
            flex: 0 0 auto;
        }

        .order-view-page .fi-header-actions-ctn .order-view-action--manual {
            background: transparent;
            box-shadow: inset 0 0 0 1px rgb(148 163 184 / 0.45);
        }

        /* The message has its own card: avoid two extra padded cards on phones. */
        .crm-mail-thread-page .fi-main { padding-inline: 8px; }

        /* Keep lead actions predictable and easy to tap instead of letting every
           label create a different-width button row. */
        .crm-mail-thread-page .fi-header-actions-ctn {
            width: 100%;
            align-items: stretch;
        }

        .crm-mail-thread-page .fi-header-actions-ctn > .fi-ac {
            display: grid;
            width: 100%;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }

        .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action {
            width: 100%;
            min-width: 0;
            min-height: 46px;
            padding: 10px 12px;
            border-radius: 12px;
            line-height: 1.2;
            box-shadow: 0 1px 2px rgb(15 23 42 / 0.08);
        }

        .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action > .fi-icon {
            width: 20px;
            height: 20px;
        }

        .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action--assistant,
        .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action--more,
        .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action--notes,
        .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action--lead,
        .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action--supplier-email {
            grid-column: 1 / -1;
        }

        .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action--lead {
            background: #fff;
            color: #1f2937;
            box-shadow: inset 0 0 0 1px #d1d5db, 0 1px 2px rgb(15 23 42 / 0.06);
        }

        .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action--lead > .fi-icon {
            color: #64748b;
        }

        /* Spam is reversible, so it should not compete visually with deletion. */
        .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action--spam {
            background: #fff1f2;
            color: #be123c;
            box-shadow: inset 0 0 0 1px #fecdd3;
        }

        .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action--spam > .fi-icon {
            color: #e11d48;
        }

        .dark .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action--lead {
            background: rgb(255 255 255 / 0.06);
            color: #f8fafc;
            box-shadow: inset 0 0 0 1px #475569;
        }

        .dark .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action--spam {
            background: rgb(159 18 57 / 0.18);
            color: #fda4af;
            box-shadow: inset 0 0 0 1px rgb(251 113 133 / 0.35);
        }

        .dark .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action--spam > .fi-icon {
            color: #fda4af;
        }

        .crm-mail-conversation .fi-section-content { padding: 0; min-width: 0; }
        .crm-mail-conversation .fi-in-repeatable.fi-contained > .fi-in-repeatable-item {
            min-width: 0;
            padding: 0;
            border-radius: 0;
            background: transparent;
            box-shadow: none;
        }
    }

    @media (max-width: 360px) {
        .order-view-page .fi-header-actions-ctn > .fi-ac {
            grid-template-columns: minmax(0, 1fr);
        }

        .order-view-page .fi-header-actions-ctn .order-view-action {
            grid-column: 1;
        }

        .crm-mail-thread-page .fi-header-actions-ctn > .fi-ac {
            grid-template-columns: minmax(0, 1fr);
        }

        .crm-mail-thread-page .fi-header-actions-ctn .crm-thread-action {
            grid-column: 1;
        }
    }
</style>

@include('partials.ios-input-zoom-fix')
