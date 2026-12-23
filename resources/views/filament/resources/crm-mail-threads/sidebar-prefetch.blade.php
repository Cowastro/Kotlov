{{-- Only the visible sidebar link to the list. Never speculate on opening an individual message. --}}
<script type="speculationrules">
{
    "prefetch": [{
        "where": {
            "and": [
                {"href_matches": "/admin/crm-mail-threads"},
                {"selector_matches": "a.fi-sidebar-item-btn:not([aria-current])"}
            ]
        },
        "eagerness": "moderate"
    }]
}
</script>
