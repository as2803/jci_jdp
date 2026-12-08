(Dataset as text, From as date, Through as date) as table =>
let
    Endpoint = "http://127.0.0.1/JCI_JDP_XAMPP/bi-feed",
    GetPage = (Page as number) as record =>
        Json.Document(Web.Contents(Endpoint, [
            Query = [
                dataset = Dataset,
                from = Date.ToText(From, [Format = "yyyy-MM-dd", Culture = "en-US"]),
                to = Date.ToText(Through, [Format = "yyyy-MM-dd", Culture = "en-US"]),
                page = Number.ToText(Page, "0", "en-US")
            ]
        ])),
    FirstPage = GetPage(1),
    Pages = List.Generate(
        () => FirstPage,
        each _ <> null,
        each if _[next_page] = null then null else GetPage(_[next_page]),
        each _[data]
    ),
    Report = Table.FromRecords(List.Combine(Pages), FirstPage[columns], MissingField.UseNull),
    NumberColumns = List.Intersect({FirstPage[columns], {
        "invoices", "taxable_sales", "gst", "total", "quantity", "on_hand", "aged_90",
        "aged_180", "unaged", "catalogue_value", "quantity_in", "quantity_out",
        "balance_after", "purchase_orders", "subtotal", "tax", "sla_hours", "completed", "within_sla", "breached",
        "average_hours", "quotations", "approved", "returned", "open_valid", "quoted_total", "approved_total"
    }}),
    Types = List.Transform(NumberColumns, each {_, type number}),
    WithDate = if List.Contains(FirstPage[columns], "movement_date") then Types & {{"movement_date", type date}} else Types,
    TypedReport = Table.TransformColumnTypes(Report, WithDate, "en-US")
in
    TypedReport
