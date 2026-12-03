---
title: End-to-End prüfen
description: Bestätigen, dass der in Betrieb genommene Schrank aus Admin-Panel und App funktioniert.
sidebar:
  order: 6
---

Diese vier Prüfungen zeigen, dass ein in Betrieb genommener Pi über das echte Backend funktioniert:
Er meldet sich, öffnet ein Fach, folgt der Tür und erholt sich von einem Ausfall. Sie für jeden neuen
Schrank durchführen. Schlägt eine fehl, hilft die
[Fehlerbehebung](/de/dokumentation/raspberry-pi/troubleshooting/).

## Der Schrank zeigt sich als verbunden

Im Admin-Panel **Schließfachschränke** öffnen. Die Zeile des Schranks sollte zeigen:

| Spalte | Erwartet |
| --- | --- |
| **Status** | online |
| **Hardware** | erreichbar. Steht dort nicht erreichbar, ist der Client online, erreicht aber das Panel nicht |

## Ein Fach öffnen

:::caution[Das gibt ein Schloss frei]
Am Schrank bleiben und die Tür freihalten.
:::

1. Den Schrank bearbeiten und bei seinen Fächern nacheinander **Öffnen** für jedes Fach wählen. Das
   Schloss dieses Fachs, und kein anderes, sollte einmal freigeben.
2. Ein Fach aus der Mobile App mit einem Konto öffnen, das Zugriff darauf hat. Das Schloss sollte noch
   einmal freigeben.

## Türereignisse erreichen die App

1. Eine Tür von Hand öffnen und schließen.
2. Admin-Panel und App beobachten. Beide sollten der Tür folgen.

Ist der Zustand immer das Gegenteil der Tür, ist die **Polarität der Schlossrückmeldung** des Schranks
falsch. Sie ändern und **Konfiguration an Client senden** wählen.

Jetzt ein Fach aus dem Panel öffnen und die Tür zuhalten. Der Client meldet die Tür als blockiert,
sobald das Panel auf die Entriegelung antwortet.

## Strom- und Netzausfall

1. Den Pi vom Strom trennen. Der Schrank sollte offline zeigen, sobald **Heartbeat-Timeout (Sekunden)**
   abgelaufen ist. Standard sind 30 Sekunden.
2. Wieder einstecken. Docker startet den Client erneut, und der Schrank sollte ohne Hilfe wieder
   online zeigen. Beim Start sendet der Client keine Entriegelung.
3. Das Netzwerk des Pi für eine Minute trennen, dann wieder verbinden. Der Client sollte sich selbst
   neu verbinden.

## Weiter

[Warten und aktualisieren](/de/dokumentation/raspberry-pi/maintenance/).
