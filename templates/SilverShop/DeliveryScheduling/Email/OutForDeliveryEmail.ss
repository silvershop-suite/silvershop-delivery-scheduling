<%-- Sent when a scheduled order goes out for delivery.
     Rides core's shared shop-email shell (SilverShop\Includes\OrderEmailHeader / OrderEmailFooter), so it has the
     same header, footer and look as the other shop emails; overriding the shell restyles them all. --%>
<% include SilverShop\Includes\OrderEmailHeader Modifier="out-for-delivery" %>
                        <tr>
                            <th class="silvershop-email__title-cell" scope="col" colspan="2">
                                <% if $SiteConfig.ShopEmailBrand %>$SiteConfig.ShopEmailBrand<% else %><span class="silvershop-email__brand">$SiteConfig.Title</span><% end_if %>
                                <h1 class="silvershop-email__title"><%t SilverShop\DeliveryScheduling\Email\DeliveryNotificationEmail.OutHeading "Your order is on its way" %></h1>
                            </th>
                        </tr>
                        <tr>
                            <td class="silvershop-email__intro silvershop-typography" colspan="2">
                                <p><%t SilverShop\DeliveryScheduling\Email\DeliveryNotificationEmail.OutIntro "Good news: your order is out for delivery and should be with you soon." %></p>
                                <% if $Order %><p><strong><%t SilverShop\DeliveryScheduling\Email\DeliveryNotificationEmail.Order "Order" %> #$Order.Reference</strong></p><% end_if %>
                                <% if $WindowSummary %>
                                    <p style="margin:14px 0;padding:12px 14px;border:1px solid #e5e5e5;background:#f8f8f8;"><strong><%t SilverShop\DeliveryScheduling\Email\DeliveryNotificationEmail.WindowLabel "Requested window" %></strong><br>$WindowSummary</p>
                                <% end_if %>
                                <p style="margin:18px 0 0;color:#888888;font-size:12px;"><%t SilverShop\DeliveryScheduling\Email\DeliveryNotificationEmail.OutFineprint "You are receiving this because your order is scheduled for delivery." %></p>
                            </td>
                        </tr>
<% include SilverShop\Includes\OrderEmailFooter %>
