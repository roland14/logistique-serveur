<?php

/*
| Notifications.
| Elles s'affichent dans l'application. Les alertes et les urgences peuvent aussi partir par courriel
| si NOTIFICATIONS_COURRIEL=true et si l'envoi de courriels est réglé dans .env (MAIL_MAILER, MAIL_HOST…).
*/
return [
    'courriel' => (bool) env('NOTIFICATIONS_COURRIEL', false),

    // Alertes quotidiennes (commande notifications:alertes, lancée chaque matin par le planificateur)
    'peremption_jours' => 30,          // lots qui périment dans ce délai
    'transit_jours' => 7,              // transferts toujours en route après ce délai
    'service_jours' => 3,              // demandes approuvées toujours pas servies après ce délai
    'parc_jours' => 15,                // documents de véhicule et permis qui expirent dans ce délai

    'conservation_jours' => 90,        // les notifications lues plus anciennes sont effacées
];
