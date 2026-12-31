%% School Clinic Management Portal ER Diagram
%% This Mermaid ER diagram shows the main database tables and relationships
%% for patients, staff, appointments, and medical records.

erDiagram
    PATIENTS {
        int patient_id PK
        string full_name
        string gender
        date date_of_birth
        string phone
        string email
    }

    STAFF {
        int staff_id PK
        string full_name
        string role
        string phone
        string email
    }

    APPOINTMENTS {
        int appointment_id PK
        int patient_id FK
        int staff_id FK
        datetime appointment_date
        string status
        string notes
    }

    MEDICAL_RECORDS {
        int record_id PK
        int patient_id FK
        int appointment_id FK
        text diagnosis
        text treatment
        date record_date
    }

    PATIENTS ||--o{ APPOINTMENTS : books}
    STAFF ||--o{ APPOINTMENTS : schedules}
    PATIENTS ||--o{ MEDICAL_RECORDS : has}
    APPOINTMENTS ||--|| MEDICAL_RECORDS : generates
